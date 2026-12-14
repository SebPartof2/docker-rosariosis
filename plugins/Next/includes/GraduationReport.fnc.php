<?php
/**
 * Graduation report (admin): the 8th or 12th grade class of the school year,
 * who graduates, their cumulative GPA and class rank
 *
 * - Who graduates comes from the student's enrollment, Rolling / Retention
 *   Options (student_enrollment.NEXT_SCHOOL): in 8th grade, "Next grade at
 *   current school" (or another school, moving on to its next grade); in 12th
 *   grade, "Do not enroll after this school year". Retain and the other choices
 *   do not graduate.
 * - The class: students enrolled in that grade level at this school on the
 *   report date (today, within the school year; its last day once it is over).
 * - GPA: every posted grade up to this school year (transfer and older grades
 *   too), the same grades as credits count (the year grade, else semesters,
 *   else quarters), weighted by credits attempted, on the school's reporting
 *   scale. Grades with no GPA value or no credits leave it unchanged.
 * - Class rank: weighted GPA of the courses that count for class rank
 *   (RosarioSIS "Affects Class Rank"), among the whole class. Ties share a rank.
 *
 * Same permissions as graduation audits.
 *
 * @package Next plugin
 */

/**
 * 8 or 12 from a grade level's short name or title ("08", "12", "8th", "Grade 12")
 *
 * @param array $level school_gradelevels row.
 *
 * @return string|null promotion (8th), graduation (12th), or null.
 */
function _nextGradReportKind( $level )
{
	foreach ( [ $level['SHORT_NAME'], $level['TITLE'] ] as $name )
	{
		if ( preg_match( '/(?<!\d)0*(8|12)(?!\d)/', (string) $name, $match ) )
		{
			return $match[1] === '8' ? 'promotion' : 'graduation';
		}
	}

	return null;
}

/**
 * The report
 *
 * @param int $grade_id Grade level (8th or 12th), 0 for the first one.
 *
 * @return array { gradeLevels, grade, school, syear, yearTitle, asOf, gpaScale, classSize, students }
 */
function NextGradReport( $grade_id )
{
	NextGradAllowed();

	$levels = [];

	foreach ( (array) DBGet( "SELECT ID,TITLE,SHORT_NAME FROM school_gradelevels
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" ) as $level )
	{
		$kind = _nextGradReportKind( $level );

		if ( $kind )
		{
			$levels[ (int) $level['ID'] ] = [ 'id' => (int) $level['ID'], 'title' => $level['TITLE'], 'kind' => $kind ];
		}
	}

	$school = [
		'title' => (string) SchoolInfo( 'TITLE' ),
		'syear' => (int) UserSyear(),
		'yearTitle' => FormatSyear( UserSyear(), Config( 'SCHOOL_SYEAR_OVER_2_YEARS' ) ),
	];

	if ( ! $levels )
	{
		return [ 'gradeLevels' => [], 'grade' => null, 'students' => [] ] + $school;
	}

	if ( ! $grade_id )
	{
		// 12th grade first.
		$by_kind = array_column( $levels, 'id', 'kind' );

		$grade_id = isset( $by_kind['graduation'] ) ? $by_kind['graduation'] : key( $levels );
	}

	if ( ! isset( $levels[ $grade_id ] ) )
	{
		NextApiSend( 404, [ 'error' => 'grade_not_found' ] );
	}

	$grade = $levels[ $grade_id ];

	// Today, within the school year.
	$year = DBGet( "SELECT MIN(START_DATE) AS START_DATE,MAX(END_DATE) AS END_DATE
		FROM school_marking_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND MP='FY'" );

	$as_of = DBDate();

	if ( ! empty( $year[1]['END_DATE'] ) && $as_of > $year[1]['END_DATE'] )
	{
		$as_of = $year[1]['END_DATE'];
	}
	elseif ( ! empty( $year[1]['START_DATE'] ) && $as_of < $year[1]['START_DATE'] )
	{
		$as_of = $year[1]['START_DATE'];
	}

	// Latest enrollment of each student in the grade on that date.
	$students_RET = DBGet( "SELECT DISTINCT ON (s.STUDENT_ID) s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,
		s.MIDDLE_NAME,s.NAME_SUFFIX,ssm.NEXT_SCHOOL,gs.PLAN_ID,
		(SELECT TITLE FROM schools sc WHERE sc.ID=ssm.NEXT_SCHOOL ORDER BY sc.SYEAR DESC LIMIT 1) AS NEXT_SCHOOL_TITLE
		FROM students s
		JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
			AND ssm.SYEAR='" . UserSyear() . "'
			AND ssm.SCHOOL_ID='" . UserSchool() . "'
			AND ssm.GRADE_ID='" . (int) $grade_id . "'
			AND ssm.START_DATE<='" . $as_of . "'
			AND (ssm.END_DATE IS NULL OR ssm.END_DATE>='" . $as_of . "')
		LEFT JOIN next_grad_students gs ON gs.STUDENT_ID=s.STUDENT_ID
			AND gs.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY s.STUDENT_ID,ssm.START_DATE DESC" );

	$student_ids = array_map( 'intval', array_column( (array) $students_RET, 'STUDENT_ID' ) );

	$data = _nextGradLoad( $student_ids );

	// Report of a past year: no grade posted later.
	foreach ( $data['lines'] as $student_id => $lines )
	{
		$data['lines'][ $student_id ] = array_values( array_filter( $lines, function( $line )
		{
			return (int) $line['SYEAR'] <= (int) UserSyear();
		} ) );
	}

	$plans = _nextGradPlans();

	$assigned = [];

	foreach ( (array) $students_RET as $row )
	{
		$assigned[ (int) $row['STUDENT_ID'] ] = $row['PLAN_ID'] ? (int) $row['PLAN_ID'] : 0;
	}

	$summaries = $assigned ?
		_nextGradSummaries( $assigned, $plans, array_fill_keys( array_keys( $assigned ), $grade_id ), $data ) :
		[];

	$scale = (float) SchoolInfo( 'REPORTING_GP_SCALE' );

	$scale = $scale > 0 ? $scale : 4.0;

	$students = [];

	foreach ( (array) $students_RET as $row )
	{
		$student_id = (int) $row['STUDENT_ID'];

		$next = $row['NEXT_SCHOOL'];

		$outcome = $next === null || $next === '' ? 'not_set' :
			( (int) $next === (int) UserSchool() ? 'next_grade' :
				( (int) $next === 0 ? 'retain' :
					( (int) $next === -1 ? 'do_not_enroll' : 'other_school' ) ) );

		$graduating = $grade['kind'] === 'graduation' ?
			$outcome === 'do_not_enroll' :
			in_array( $outcome, [ 'next_grade', 'other_school' ], true );

		$gpa = _nextGradReportGpa( issetVal( $data['lines'][ $student_id ], [] ), $scale );

		$summary = $summaries[ $student_id ];

		$students[] = [
			'studentId' => $student_id,
			'firstName' => $row['FIRST_NAME'],
			'middleName' => (string) $row['MIDDLE_NAME'],
			'lastName' => $row['LAST_NAME'],
			'nameSuffix' => (string) $row['NAME_SUFFIX'],
			'outcome' => $outcome,
			'nextSchool' => $outcome === 'other_school' ? (string) $row['NEXT_SCHOOL_TITLE'] : null,
			'graduating' => $graduating,
			'gpa' => $gpa['weighted'],
			'unweightedGpa' => $gpa['unweighted'],
			'rankGpa' => $gpa['rank'],
			'rank' => null,
			'earned' => $summary['earned'],
			'inProgress' => $summary['inProgress'],
			'required' => $summary['required'],
			'status' => $summary['status'],
			'planId' => $assigned[ $student_id ] && isset( $plans[ $assigned[ $student_id ] ] ) ? $assigned[ $student_id ] : null,
		];
	}

	// Class rank among the whole class; ties share a rank (1, 2, 2, 4).
	$ranked = array_filter( $students, function( $student )
	{
		return $student['rankGpa'] !== null;
	} );

	usort( $ranked, function( $a, $b )
	{
		return $b['rankGpa'] <=> $a['rankGpa'];
	} );

	$ranks = [];

	$previous = null;

	foreach ( array_values( $ranked ) as $index => $student )
	{
		$rank = $previous !== null && $student['rankGpa'] === $previous['gpa'] ? $previous['rank'] : $index + 1;

		$ranks[ $student['studentId'] ] = $rank;

		$previous = [ 'gpa' => $student['rankGpa'], 'rank' => $rank ];
	}

	foreach ( $students as &$student )
	{
		$student['rank'] = isset( $ranks[ $student['studentId'] ] ) ? $ranks[ $student['studentId'] ] : null;
	}

	unset( $student );

	return $school + [
		'gradeLevels' => array_values( $levels ),
		'grade' => $grade,
		'asOf' => $as_of,
		'gpaScale' => $scale,
		'classSize' => count( $ranks ),
		'plans' => array_values( array_map( function( $plan )
		{
			return [ 'id' => $plan['id'], 'title' => $plan['title'] ];
		}, $plans ) ),
		'students' => $students,
	];
}

/**
 * Cumulative GPA of a student's posted grades
 *
 * @param array $lines Posted grades (_nextGradLoad()).
 * @param float $scale School's reporting GPA scale.
 *
 * @return array { weighted, unweighted, rank } null when no grade has a GPA value.
 */
function _nextGradReportGpa( $lines, $scale )
{
	$sections = [];

	foreach ( $lines as $line )
	{
		if ( ! in_array( $line['MP_TYPE'], [ 'year', 'semester', 'quarter' ], true ) )
		{
			continue;
		}

		// Same sections as _nextGradInstances().
		$key = $line['COURSE_PERIOD_ID'] ?
			'cp' . (int) $line['COURSE_PERIOD_ID'] :
			'h' . (int) $line['SYEAR'] . '-' . (int) $line['SCHOOL_ID'] . '-' . mb_strtolower( trim( (string) $line['COURSE_TITLE'] ) );

		$sections[ $key ][] = $line;
	}

	$sum = [ 'weighted' => 0, 'unweighted' => 0, 'rank' => 0 ];

	$credits = [ 'weighted' => 0, 'unweighted' => 0, 'rank' => 0 ];

	foreach ( $sections as $section )
	{
		foreach ( _nextGradCountedLines( $section ) as $line )
		{
			$gp_scale = (float) $line['GP_SCALE'];

			$attempted = (float) $line['CREDIT_ATTEMPTED'];

			if ( $gp_scale <= 0 || $attempted <= 0 )
			{
				continue;
			}

			if ( $line['WEIGHTED_GP'] !== null && $line['WEIGHTED_GP'] !== '' )
			{
				$points = (float) $line['WEIGHTED_GP'] / $gp_scale * $attempted;

				$sum['weighted'] += $points;

				$credits['weighted'] += $attempted;

				if ( $line['CLASS_RANK'] === 'Y' )
				{
					$sum['rank'] += $points;

					$credits['rank'] += $attempted;
				}
			}

			if ( $line['UNWEIGHTED_GP'] !== null && $line['UNWEIGHTED_GP'] !== '' )
			{
				$sum['unweighted'] += (float) $line['UNWEIGHTED_GP'] / $gp_scale * $attempted;

				$credits['unweighted'] += $attempted;
			}
		}
	}

	$gpa = [];

	foreach ( $sum as $key => $value )
	{
		// 3 decimals: shown with 2, ties in class rank on 3.
		$gpa[ $key ] = $credits[ $key ] > 0 ? round( $value / $credits[ $key ] * $scale, 3 ) : null;
	}

	return $gpa;
}
