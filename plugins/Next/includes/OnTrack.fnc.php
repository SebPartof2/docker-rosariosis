<?php
/**
 * On Track (admin): a grade level's students for a quarter, their average grade
 * and the classes they are failing.
 *
 * Each class's grade is the posted quarter grade (report card) when there is one,
 * else the teacher's grade book total now (FinalGradesQtrOrProCalculate(), run as
 * the teacher: NextAsTeacher()). A class is failing when its grade earns no credit,
 * RosarioSIS's rule in Input Final Grades: the grade's GPA value is 0 or below the
 * grading scale's Minimum Passing Grade.
 *
 * Requires Student.fnc.php and Gradebook.fnc.php.
 *
 * @package Next plugin
 */

/**
 * On Track payload
 *
 * @param int $grade_id Grade level ID, 0 for the default (12th, else 8th, else the highest).
 * @param int $mp_id    Quarter ID, 0 for the current one.
 *
 * @return array
 */
function NextOnTrack( $grade_id, $mp_id )
{
	if ( ! AllowUse( 'Students/Student.php' ) || ! AllowUse( 'Grades/StudentGrades.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$quarters = NextGradebookQuarters();

	if ( ! $quarters )
	{
		NextApiSend( 409, [ 'error' => 'no_marking_period' ] );
	}

	$mp_id = $mp_id ? NextGradebookMP( $mp_id ) : (int) UserMP();

	if ( ! $mp_id )
	{
		$mp_id = $quarters[0]['id'];
	}

	$levels = _nextOnTrackGradeLevels();

	$level = null;

	foreach ( $levels as $one )
	{
		if ( $grade_id ? $one['id'] === (int) $grade_id : false )
		{
			$level = $one;
		}
	}

	if ( $grade_id && ! $level )
	{
		NextApiSend( 400, [ 'error' => 'bad_grade_level' ] );
	}

	if ( ! $level )
	{
		$level = _nextOnTrackDefaultLevel( $levels );
	}

	$mp = null;

	foreach ( $quarters as $quarter )
	{
		if ( $quarter['id'] === $mp_id )
		{
			$mp = $quarter;
		}
	}

	$payload = [
		'gradeLevels' => $levels,
		'gradeLevel' => $level,
		'markingPeriod' => $mp,
		'markingPeriods' => $quarters,
		'currentMarkingPeriodId' => (int) UserMP(),
		'showPercent' => (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' ) >= 0,
		'showLetter' => (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' ) <= 0,
		'students' => [],
	];

	if ( ! $level )
	{
		return $payload;
	}

	$payload['students'] = _nextOnTrackStudents( $level['id'], $mp );

	return $payload;
}

/**
 * Grade levels of the school; those for transitions (8th, 12th) flagged
 *
 * @return array [ { id, title, shortName, key } ] key: true for 8th and 12th.
 */
function _nextOnTrackGradeLevels()
{
	$levels_RET = DBGet( "SELECT gl.ID,gl.TITLE,gl.SHORT_NAME,
		(SELECT COUNT(1) FROM student_enrollment ssm
			WHERE ssm.GRADE_ID=gl.ID
			AND ssm.SYEAR='" . UserSyear() . "'
			AND ssm.SCHOOL_ID='" . UserSchool() . "'
			AND ssm.START_DATE<='" . DBDate() . "'
			AND (ssm.END_DATE IS NULL OR ssm.END_DATE>='" . DBDate() . "')) AS STUDENTS
		FROM school_gradelevels gl
		WHERE gl.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY gl.SORT_ORDER IS NULL,gl.SORT_ORDER,gl.TITLE" );

	return array_values( array_map( function( $level )
	{
		$number = _nextOnTrackGradeNumber( $level );

		return [
			'id' => (int) $level['ID'],
			'title' => $level['TITLE'],
			'shortName' => $level['SHORT_NAME'],
			'students' => (int) $level['STUDENTS'],
			'key' => $number === 8 || $number === 12,
			'number' => $number,
		];
	}, (array) $levels_RET ) );
}

/**
 * Grade number from a grade level's short name or title: "08", "12", "8th", "Grade 12"
 *
 * @param array $level Grade level row.
 *
 * @return int|null
 */
function _nextOnTrackGradeNumber( $level )
{
	foreach ( [ $level['SHORT_NAME'], $level['TITLE'] ] as $text )
	{
		if ( preg_match( '/^\D*?0*(\d{1,2})(st|nd|rd|th)?\b/i', (string) $text, $m ) )
		{
			return (int) $m[1];
		}
	}

	return null;
}

/**
 * Default grade level: 12th with students, else 8th with students, else 12th or 8th, else the first with students
 *
 * @param array $levels Grade levels.
 *
 * @return array|null
 */
function _nextOnTrackDefaultLevel( $levels )
{
	foreach ( [ [ 12, true ], [ 8, true ], [ 12, false ], [ 8, false ] ] as list( $number, $with_students ) )
	{
		foreach ( $levels as $level )
		{
			if ( $level['number'] === $number && ( ! $with_students || $level['students'] ) )
			{
				return $level;
			}
		}
	}

	foreach ( $levels as $level )
	{
		if ( $level['students'] )
		{
			return $level;
		}
	}

	return $levels ? $levels[0] : null;
}

/**
 * Students of the grade level enrolled on the (sim) date, with their classes' grades
 *
 * @param int   $grade_id Grade level ID.
 * @param array $mp       Quarter: id, startDate, endDate.
 *
 * @return array
 */
function _nextOnTrackStudents( $grade_id, $mp )
{
	$mp_id = (int) $mp['id'];

	$students_RET = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.MIDDLE_NAME,s.LAST_NAME,s.NAME_SUFFIX
		FROM students s
		JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
		WHERE ssm.SYEAR='" . UserSyear() . "'
		AND ssm.SCHOOL_ID='" . UserSchool() . "'
		AND ssm.GRADE_ID='" . (int) $grade_id . "'
		AND ssm.START_DATE<='" . DBDate() . "'
		AND (ssm.END_DATE IS NULL OR ssm.END_DATE>='" . DBDate() . "')
		ORDER BY LOWER(s.LAST_NAME),LOWER(s.FIRST_NAME),s.STUDENT_ID" );

	if ( ! $students_RET )
	{
		return [];
	}

	$student_ids = implode( ',', array_unique( array_map( 'intval', array_column( $students_RET, 'STUDENT_ID' ) ) ) );

	// Graded classes of the quarter (as the student profile's grades).
	$classes_RET = DBGet( "SELECT * FROM (SELECT DISTINCT s.STUDENT_ID,cp.COURSE_PERIOD_ID,cp.COURSE_ID,cp.TEACHER_ID,cp.GRADE_SCALE_ID,
		c.TITLE AS COURSE_TITLE,cs.TITLE AS SUBJECT_TITLE,cp.SHORT_NAME,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST,st.TITLE AS TEACHER_TITLE,
		(SELECT MIN(sp.SORT_ORDER) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT,
		(SELECT MIN(sp.SHORT_NAME) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD
		FROM schedule s
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		WHERE s.STUDENT_ID IN (" . $student_ids . ")
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND s.MARKING_PERIOD_ID IN (" . GetAllMP( 'QTR', $mp_id ) . ")
		AND s.START_DATE<='" . $mp['endDate'] . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . $mp['startDate'] . "')
		AND cp.GRADE_SCALE_ID IS NOT NULL) classes
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,COURSE_TITLE" );

	// Grade book totals: one calculation per section, as its teacher.
	$sections = [];

	foreach ( (array) $classes_RET as $class )
	{
		$sections[ (int) $class['COURSE_PERIOD_ID'] ] = $class;
	}

	$totals = [];

	foreach ( $sections as $cp_id => $class )
	{
		$totals[ $cp_id ] = NextAsTeacher( $class['TEACHER_ID'], $cp_id, function() use ( $cp_id, $mp_id )
		{
			return FinalGradesQtrOrProCalculate( $cp_id, $mp_id );
		} );
	}

	// Posted quarter grades.
	$posted_RET = DBGet( "SELECT STUDENT_ID,COURSE_PERIOD_ID,REPORT_CARD_GRADE_ID,GRADE_LETTER,GRADE_PERCENT
		FROM student_report_card_grades
		WHERE STUDENT_ID IN (" . $student_ids . ")
		AND MARKING_PERIOD_ID='" . $mp_id . "'
		AND COURSE_PERIOD_ID IS NOT NULL" );

	$posted = [];

	foreach ( (array) $posted_RET as $row )
	{
		$posted[ (int) $row['STUDENT_ID'] ][ (int) $row['COURSE_PERIOD_ID'] ] = $row;
	}

	// Missing work: due assignments of the quarter with no grade (counted as 0).
	$missing = [];

	if ( $sections )
	{
		$missing_RET = DBGet( "SELECT s.STUDENT_ID,s.COURSE_PERIOD_ID,COUNT(1) AS N
			FROM schedule s
			JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
			JOIN gradebook_assignments ga ON ga.STAFF_ID=cp.TEACHER_ID
				AND (ga.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID OR ga.COURSE_ID=cp.COURSE_ID)
				AND ga.MARKING_PERIOD_ID='" . $mp_id . "'
			WHERE s.STUDENT_ID IN (" . $student_ids . ")
			AND s.COURSE_PERIOD_ID IN (" . implode( ',', array_keys( $sections ) ) . ")
			AND s.MARKING_PERIOD_ID IN (" . GetAllMP( 'QTR', $mp_id ) . ")
			AND ga.POINTS>0
			AND (ga.ASSIGNED_DATE IS NULL OR ga.ASSIGNED_DATE<='" . DBDate() . "')
			AND (ga.DUE_DATE IS NULL OR ga.DUE_DATE<='" . DBDate() . "')
			AND (ga.DUE_DATE IS NULL OR ga.DUE_DATE>=s.START_DATE)
			AND NOT EXISTS(SELECT 1 FROM gradebook_grades g
				WHERE g.ASSIGNMENT_ID=ga.ASSIGNMENT_ID
				AND g.STUDENT_ID=s.STUDENT_ID
				AND g.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
				AND g.POINTS IS NOT NULL)
			GROUP BY s.STUDENT_ID,s.COURSE_PERIOD_ID" );

		foreach ( (array) $missing_RET as $row )
		{
			$missing[ (int) $row['STUDENT_ID'] ][ (int) $row['COURSE_PERIOD_ID'] ] = (int) $row['N'];
		}
	}

	$scale_grades = _nextOnTrackScaleGrades();

	$by_student = [];

	foreach ( (array) $classes_RET as $class )
	{
		$student_id = (int) $class['STUDENT_ID'];

		$cp_id = (int) $class['COURSE_PERIOD_ID'];

		$post = issetVal( $posted[ $student_id ][ $cp_id ] );

		if ( $post && ( $post['GRADE_LETTER'] !== null || $post['GRADE_PERCENT'] !== null ) )
		{
			$source = 'posted';
			$grade_id = $post['REPORT_CARD_GRADE_ID'];
			$letter = $post['GRADE_LETTER'];
			$percent = $post['GRADE_PERCENT'];
		}
		else
		{
			$total = issetVal( $totals[ $cp_id ][ $student_id ][1], [] );

			$source = 'gradebook';
			$grade_id = issetVal( $total['REPORT_CARD_GRADE_ID'] );
			$letter = issetVal( $total['GRADE_LETTER'] );
			$percent = issetVal( $total['GRADE_PERCENT'] );
		}

		$percent = $percent === null || $percent === '' ? null : (float) $percent;

		$letter = $letter === '' ? null : $letter;

		$scale_grade = _nextOnTrackScaleGrade( $scale_grades, $class['GRADE_SCALE_ID'], $grade_id, $letter );

		$has_grade = $percent !== null || $letter !== null;

		$by_student[ $student_id ][] = [
			'coursePeriodId' => $cp_id,
			'period' => $class['PERIOD'],
			'courseTitle' => ParseMLField( $class['COURSE_TITLE'] ),
			'subject' => ParseMLField( (string) $class['SUBJECT_TITLE'] ),
			'sectionCode' => $class['SHORT_NAME'],
			'teacher' => trim( $class['TEACHER_FIRST'] . ' ' . $class['TEACHER_LAST'] ),
			'teacherShort' => trim( ( $class['TEACHER_TITLE'] ? $class['TEACHER_TITLE'] . ' ' : '' ) . $class['TEACHER_LAST'] ),
			'source' => $has_grade ? $source : null,
			'letter' => $letter,
			'percent' => $percent,
			'gpa' => $scale_grade && $scale_grade['gpa'] !== null ? $scale_grade['gpa'] : null,
			'failing' => $has_grade && $scale_grade ? $scale_grade['failing'] : false,
			'missing' => issetVal( $missing[ $student_id ][ $cp_id ], 0 ),
		];
	}

	$students = [];

	foreach ( $students_RET as $student )
	{
		$student_id = (int) $student['STUDENT_ID'];

		$classes = issetVal( $by_student[ $student_id ], [] );

		$percents = array_filter( array_column( $classes, 'percent' ), function( $p )
		{
			return $p !== null;
		} );

		$gpas = array_filter( array_column( $classes, 'gpa' ), function( $g )
		{
			return $g !== null;
		} );

		$students[] = [
			'studentId' => $student_id,
			'firstName' => $student['FIRST_NAME'],
			'middleName' => (string) $student['MIDDLE_NAME'],
			'lastName' => $student['LAST_NAME'],
			'nameSuffix' => (string) $student['NAME_SUFFIX'],
			'average' => $percents ? round( array_sum( $percents ) / count( $percents ), 1 ) : null,
			'gpa' => $gpas ? round( array_sum( $gpas ) / count( $gpas ), 2 ) : null,
			'graded' => count( $percents ),
			'failing' => count( array_filter( array_column( $classes, 'failing' ) ) ),
			'missing' => array_sum( array_column( $classes, 'missing' ) ),
			'classes' => $classes,
		];
	}

	return $students;
}

/**
 * Report card grades of the school year's grading scales, with the passing rule
 *
 * @return array [ scale_id => [ grade_id => { title, gpa, failing } ] ]
 */
function _nextOnTrackScaleGrades()
{
	$grades_RET = DBGet( "SELECT rcg.ID,rcg.TITLE,rcg.GPA_VALUE,rcg.GRADE_SCALE_ID,gs.GP_PASSING_VALUE
		FROM report_card_grades rcg
		JOIN report_card_grade_scales gs ON gs.ID=rcg.GRADE_SCALE_ID
		WHERE rcg.SYEAR='" . UserSyear() . "'
		AND rcg.SCHOOL_ID='" . UserSchool() . "'" );

	$scales = [];

	foreach ( (array) $grades_RET as $grade )
	{
		$gpa = $grade['GPA_VALUE'] === null ? null : (float) $grade['GPA_VALUE'];

		$scales[ (int) $grade['GRADE_SCALE_ID'] ][ (int) $grade['ID'] ] = [
			'title' => $grade['TITLE'],
			'gpa' => $gpa,
			// Input Final Grades: credit earned when the GPA value is not 0 and >= the passing value.
			// A grade without GPA value (N/A) is not graded: not failing.
			'failing' => $gpa !== null && ( ! $gpa || $gpa < (float) $grade['GP_PASSING_VALUE'] ),
		];
	}

	return $scales;
}

/**
 * The class's report card grade, by ID, else by letter on the section's scale
 *
 * @param array       $scales   _nextOnTrackScaleGrades().
 * @param int         $scale_id Section's grading scale.
 * @param int|null    $grade_id Report card grade ID.
 * @param string|null $letter   Letter.
 *
 * @return array|null { title, gpa, failing }
 */
function _nextOnTrackScaleGrade( $scales, $scale_id, $grade_id, $letter )
{
	$scale = issetVal( $scales[ (int) $scale_id ], [] );

	if ( $grade_id && isset( $scale[ (int) $grade_id ] ) )
	{
		return $scale[ (int) $grade_id ];
	}

	if ( $letter === null )
	{
		return null;
	}

	foreach ( $scale as $grade )
	{
		if ( mb_strtoupper( $grade['title'] ) === mb_strtoupper( $letter ) )
		{
			return $grade;
		}
	}

	return null;
}
