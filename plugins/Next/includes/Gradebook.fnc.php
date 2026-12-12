<?php
/**
 * Gradebook: read and save grades, as modules/Grades/Grades.php does
 *
 * Totals come from RosarioSIS's own calculation (FinalGradesQtrOrProCalculate()),
 * so Next shows the same percent and letter as the classic Gradebook and
 * Input Final Grades. Points entry accepts what Grades.php accepts:
 * points, "*" (excused), "85%" or a letter grade of the section's scale.
 *
 * @package Next plugin
 */

require_once 'ProgramFunctions/_makeLetterGrade.fnc.php';
require_once 'modules/Grades/includes/FinalGrades.inc.php';

/**
 * Gradebook payload for the current marking period (quarter)
 *
 * @param int $course_period_id Course period ID.
 *
 * @return array
 */
function NextGradebook( $course_period_id )
{
	$section = _nextGradebookSection( $course_period_id );

	$mp_id = (int) UserMP();

	$config = ProgramUserConfig( 'Gradebook' );

	$letter_percent = (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' );

	$types = _nextGradebookTypes( $section );

	$assignments = _nextGradebookAssignments( $section );

	$roster = NextApiRoster( DBDate(), [
		'SELECT' => ",GREATEST(ssm.START_DATE,ss.START_DATE) AS ACTIVE_START,LEAST(ssm.END_DATE,ss.END_DATE) AS ACTIVE_END",
	] );

	$grades_RET = DBGet( "SELECT g.STUDENT_ID,g.ASSIGNMENT_ID,g.POINTS,g.COMMENT
		FROM gradebook_grades g
		JOIN gradebook_assignments a ON a.ASSIGNMENT_ID=g.ASSIGNMENT_ID
		WHERE a.MARKING_PERIOD_ID='" . $mp_id . "'
		AND g.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );

	$grades = [];

	foreach ( (array) $grades_RET as $grade )
	{
		$grades[ (int) $grade['STUDENT_ID'] ][ (int) $grade['ASSIGNMENT_ID'] ] = $grade;
	}

	$submissions = [];

	$submission_ids = array_keys( array_filter( $assignments, function( $a )
	{
		return $a['SUBMISSION'] === 'Y';
	} ) );

	if ( $submission_ids )
	{
		$submissions_RET = DBGet( "SELECT STUDENT_ID,ASSIGNMENT_ID
			FROM student_assignments
			WHERE ASSIGNMENT_ID IN (" . implode( ',', $submission_ids ) . ")" );

		foreach ( (array) $submissions_RET as $submission )
		{
			$submissions[ (int) $submission['STUDENT_ID'] ][ (int) $submission['ASSIGNMENT_ID'] ] = true;
		}
	}

	// Totals: same functions as the classic Gradebook "Totals" view.
	$totals = $assignments ? FinalGradesQtrOrProCalculate( UserCoursePeriod(), $mp_id ) : [];

	$points = $assignments ? FinalGradesGetAssignmentsPoints( UserCoursePeriod(), $mp_id ) : [];

	$type_totals = [];

	foreach ( $types as $type_id => $type )
	{
		$type_totals[ $type_id ] = $assignments ? FinalGradesQtrOrProCalculate( UserCoursePeriod(), $mp_id, $type_id ) : [];
	}

	$students = [];

	foreach ( (array) $roster as $student )
	{
		$student_id = (int) $student['STUDENT_ID'];

		$student_points = $student_total = 0;

		foreach ( (array) issetVal( $points[ $student_id ], [] ) as $partial )
		{
			$student_points += (float) $partial['PARTIAL_POINTS'];

			$student_total += (float) $partial['PARTIAL_TOTAL'];
		}

		$total = issetVal( $totals[ $student_id ][1], [] );

		$by_type = [];

		foreach ( $type_totals as $type_id => $type_total )
		{
			$by_type[ $type_id ] = isset( $type_total[ $student_id ][1]['GRADE_PERCENT'] ) ?
				(float) $type_total[ $student_id ][1]['GRADE_PERCENT'] : null;
		}

		$student_grades = [];

		foreach ( (array) issetVal( $grades[ $student_id ], [] ) as $assignment_id => $grade )
		{
			$student_grades[ $assignment_id ] = [
				'points' => $grade['POINTS'] === null ? null : (float) $grade['POINTS'],
				'comment' => (string) $grade['COMMENT'],
			];
		}

		foreach ( (array) issetVal( $submissions[ $student_id ], [] ) as $assignment_id => $submitted )
		{
			if ( ! isset( $student_grades[ $assignment_id ] ) )
			{
				$student_grades[ $assignment_id ] = [ 'points' => null, 'comment' => '' ];
			}

			$student_grades[ $assignment_id ]['submitted'] = true;
		}

		$students[] = [
			'studentId' => $student_id,
			'name' => $student['FULL_NAME'],
			'lastName' => $student['LAST_NAME'],
			'firstName' => $student['FIRST_NAME'],
			'grade' => $student['GRADE_SHORT'],
			'activeStart' => $student['ACTIVE_START'],
			'activeEnd' => $student['ACTIVE_END'],
			'total' => [
				'points' => $points ? round( $student_points, 2 ) : null,
				'possible' => $points ? round( $student_total, 2 ) : null,
				'percent' => isset( $total['GRADE_PERCENT'] ) ? (float) $total['GRADE_PERCENT'] : null,
				'letter' => isset( $total['GRADE_LETTER'] ) ? $total['GRADE_LETTER'] : null,
			],
			'byType' => (object) $by_type,
			'grades' => (object) $student_grades,
		];
	}

	$mp = DBGet( "SELECT MARKING_PERIOD_ID,TITLE,SHORT_NAME,START_DATE,END_DATE
		FROM school_marking_periods
		WHERE MARKING_PERIOD_ID='" . $mp_id . "'" );

	return [
		'section' => NextApiSectionPayload( $section ),
		'markingPeriod' => $mp ? [
			'id' => (int) $mp[1]['MARKING_PERIOD_ID'],
			'title' => $mp[1]['TITLE'],
			'shortName' => $mp[1]['SHORT_NAME'],
			'startDate' => $mp[1]['START_DATE'],
			'endDate' => $mp[1]['END_DATE'],
		] : null,
		'today' => DBDate(),
		'editable' => _nextGradebookEditable(),
		'weighted' => ! empty( $config['WEIGHT'] ),
		// RosarioSIS "Grades > Configuration": >= 0 shows percent, <= 0 shows letter.
		'showPercent' => $letter_percent >= 0,
		'showLetter' => $letter_percent <= 0,
		'types' => array_values( array_map( function( $type )
		{
			return [
				'id' => (int) $type['ASSIGNMENT_TYPE_ID'],
				'title' => $type['TITLE'],
				'color' => $type['COLOR'],
				'percent' => $type['FINAL_GRADE_PERCENT'] === null ? null : (float) $type['FINAL_GRADE_PERCENT'],
			];
		}, $types ) ),
		'assignments' => array_values( array_map( function( $a )
		{
			return [
				'id' => (int) $a['ASSIGNMENT_ID'],
				'typeId' => (int) $a['ASSIGNMENT_TYPE_ID'],
				'title' => $a['TITLE'],
				'points' => (float) $a['POINTS'],
				'assignedDate' => $a['ASSIGNED_DATE'],
				'dueDate' => $a['DUE_DATE'],
				'due' => $a['DUE'] === 'Y',
				'submission' => $a['SUBMISSION'] === 'Y',
			];
		}, $assignments ) ),
		'students' => $students,
	];
}

/**
 * Save grades
 *
 * Body: { coursePeriodId, grades: [ { studentId, assignmentId, points, comment? } ] }
 * points: "" clears, "*" excused, "85%", a letter grade, or points.
 *
 * @param array $body Request body.
 *
 * @return array Fresh gradebook payload.
 */
function NextGradebookSave( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextGradebookSection( $course_period_id );

	if ( ! _nextGradebookEditable() )
	{
		NextApiSend( 403, [ 'error' => 'not_editable' ] );
	}

	$entries = issetVal( $body['grades'], [] );

	if ( ! is_array( $entries ) || ! $entries )
	{
		NextApiSend( 400, [ 'error' => 'no_grades' ] );
	}

	$assignments = _nextGradebookAssignments( $section );

	// Students ever scheduled in the section (grades of dropped students stay editable).
	$scheduled_RET = DBGet( "SELECT DISTINCT STUDENT_ID
		FROM schedule
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );

	$scheduled = array_flip( array_map( 'intval', array_column( (array) $scheduled_RET, 'STUDENT_ID' ) ) );

	include_once 'ProgramFunctions/_makePercentGrade.fnc.php';

	$clean = [];

	foreach ( $entries as $entry )
	{
		$student_id = (int) issetVal( $entry['studentId'] );

		$assignment_id = (int) issetVal( $entry['assignmentId'] );

		if ( ! isset( $scheduled[ $student_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'student_not_in_section', 'studentId' => $student_id ] );
		}

		if ( empty( $assignments[ $assignment_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_assignment', 'assignmentId' => $assignment_id ] );
		}

		$columns = [];

		if ( array_key_exists( 'points', $entry ) )
		{
			$parsed = _nextParsePoints( (string) $entry['points'], $assignments[ $assignment_id ]['POINTS'] );

			if ( $parsed === false )
			{
				NextApiSend( 400, [
					'error' => 'bad_points',
					'studentId' => $student_id,
					'assignmentId' => $assignment_id,
				] );
			}

			$columns['POINTS'] = $parsed;
		}

		if ( array_key_exists( 'comment', $entry ) )
		{
			$columns['COMMENT'] = trim( (string) $entry['comment'] );
		}

		if ( $columns )
		{
			$clean[] = [ $student_id, $assignment_id, $columns ];
		}
	}

	$current_RET = DBGet( "SELECT g.STUDENT_ID,g.ASSIGNMENT_ID
		FROM gradebook_grades g
		JOIN gradebook_assignments a ON a.ASSIGNMENT_ID=g.ASSIGNMENT_ID
		WHERE a.MARKING_PERIOD_ID='" . UserMP() . "'
		AND g.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );

	$current = [];

	foreach ( (array) $current_RET as $row )
	{
		$current[ (int) $row['STUDENT_ID'] ][ (int) $row['ASSIGNMENT_ID'] ] = true;
	}

	$saved = false;

	db_trans_start();

	foreach ( $clean as list( $student_id, $assignment_id, $columns ) )
	{
		do_action( 'Grades/Grades.php|before_save', [ $student_id, $assignment_id, &$columns ] );

		if ( ! empty( $current[ $student_id ][ $assignment_id ] ) )
		{
			$saved = DBUpdate(
				'gradebook_grades',
				$columns,
				[
					'STUDENT_ID' => $student_id,
					'COURSE_PERIOD_ID' => UserCoursePeriod(),
					'ASSIGNMENT_ID' => $assignment_id,
				]
			) || $saved;
		}
		elseif ( issetVal( $columns['POINTS'], '' ) !== ''
			|| issetVal( $columns['COMMENT'], '' ) !== '' )
		{
			$saved = DBInsert(
				'gradebook_grades',
				[
					'STUDENT_ID' => $student_id,
					'COURSE_PERIOD_ID' => UserCoursePeriod(),
					'ASSIGNMENT_ID' => $assignment_id,
					'POINTS' => issetVal( $columns['POINTS'], '' ),
					'COMMENT' => issetVal( $columns['COMMENT'], '' ),
				]
			) || $saved;
		}
	}

	db_trans_commit();

	$config = ProgramUserConfig( 'Gradebook' );

	if ( $saved && ! empty( $config['AUTO_SAVE_FINAL_GRADES'] ) )
	{
		// Grades.php runs this in a background AJAX call; here the request is already an API call.
		FinalGradesAllMPSave( UserCoursePeriod(), UserMP() );
	}

	return NextGradebook( $course_period_id );
}

/**
 * Points as Grades.php converts them
 *
 * @param string $value           Entered value.
 * @param float  $assignment_points Assignment points.
 *
 * @return string|false Points ("" to clear, "-1" excused), false if not understood.
 */
function _nextParsePoints( $value, $assignment_points )
{
	$value = trim( $value );

	if ( $value === '' )
	{
		return '';
	}

	if ( $value === '*' )
	{
		return '-1';
	}

	// Decimal comma, ie "10,5".
	$value = str_replace( ',', '.', $value );

	if ( mb_substr( $value, -1 ) === '%' )
	{
		$number = mb_substr( $value, 0, -1 );

		if ( ! is_numeric( $number ) )
		{
			return false;
		}

		$points = $number * $assignment_points / 100;
	}
	elseif ( is_numeric( $value ) )
	{
		$points = (float) $value;
	}
	else
	{
		// Letter grade of the section's grading scale. _makePercentGrade() returns 0
		// for an unknown letter: refuse it instead of saving a zero.
		$is_letter = DBGetOne( "SELECT 1
			FROM report_card_grades rcg
			JOIN course_periods cp ON cp.GRADE_SCALE_ID=rcg.GRADE_SCALE_ID
			WHERE cp.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
			AND rcg.SYEAR='" . UserSyear() . "'
			AND rcg.SCHOOL_ID='" . UserSchool() . "'
			AND UPPER(rcg.TITLE)=UPPER('" . DBEscapeString( $value ) . "')" );

		if ( ! $is_letter )
		{
			return false;
		}

		$percent = _makePercentGrade( $value, UserCoursePeriod() );

		$points = $percent * $assignment_points / 100;
	}

	if ( $points < 0 )
	{
		$points = 0;
	}
	elseif ( $points > 9999.99 )
	{
		$points = 9999.99;
	}

	return (string) round( $points, 2 );
}

/**
 * Section with a gradebook, current course period set
 *
 * @param int $course_period_id Course period ID.
 *
 * @return array Section row.
 */
function _nextGradebookSection( $course_period_id )
{
	if ( ! AllowUse( 'Grades/Grades.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$section = NextApiSection( $course_period_id );

	if ( ! $section['GRADE_SCALE_ID'] )
	{
		NextApiSend( 409, [ 'error' => 'no_gradebook' ] );
	}

	if ( ! UserMP() )
	{
		NextApiSend( 409, [ 'error' => 'no_marking_period' ] );
	}

	return $section;
}

/**
 * Teacher can edit gradebook grades of the current marking period (Grades.php rule)
 *
 * @return bool
 */
function _nextGradebookEditable()
{
	return ProgramConfig( 'grades', 'GRADES_GRADEBOOK_TEACHER_ALLOW_EDIT' )
		|| GetCurrentMP( 'QTR', DBDate(), false ) == UserMP()
		|| GetMP( UserMP(), 'END_DATE' ) > DBDate();
}

/**
 * Assignment types (categories) of the section, by ID (Grades.php query)
 *
 * @param array $section Section row.
 *
 * @return array
 */
function _nextGradebookTypes( $section )
{
	$types_RET = DBGet( "SELECT ASSIGNMENT_TYPE_ID,TITLE,FINAL_GRADE_PERCENT,COLOR
		FROM gradebook_assignment_types gt
		WHERE (STAFF_ID='" . User( 'STAFF_ID' ) . "'
			OR EXISTS(SELECT 1 FROM gradebook_assignments
				WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'
				AND (COURSE_ID='" . (int) $section['COURSE_ID'] . "' OR COURSE_PERIOD_ID='" . UserCoursePeriod() . "')
				AND ASSIGNMENT_TYPE_ID=gt.ASSIGNMENT_TYPE_ID
				AND MARKING_PERIOD_ID='" . UserMP() . "'))
		AND COURSE_ID='" . (int) $section['COURSE_ID'] . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	$types = [];

	foreach ( (array) $types_RET as $type )
	{
		$type['TITLE'] = ParseMLField( $type['TITLE'] );

		$types[ (int) $type['ASSIGNMENT_TYPE_ID'] ] = $type;
	}

	return $types;
}

/**
 * Assignments of the section in the current marking period, by ID, in Grades.php order
 * DUE: assigned and due by the (sim) date, or the marking period is over.
 *
 * @param array $section Section row.
 *
 * @return array
 */
function _nextGradebookAssignments( $section )
{
	$sorting = Preferences( 'ASSIGNMENT_SORTING', 'Gradebook' );

	if ( ! in_array( $sorting, [ 'ASSIGNMENT_ID', 'DUE_DATE', 'ASSIGNED_DATE', 'TITLE' ], true ) )
	{
		$sorting = 'ASSIGNMENT_ID';
	}

	$assignments_RET = DBGet( "SELECT ga.ASSIGNMENT_ID,ga.ASSIGNMENT_TYPE_ID,ga.TITLE,ga.POINTS,ga.ASSIGNED_DATE,
		ga.DUE_DATE,ga.SUBMISSION,
		CASE WHEN (ga.ASSIGNED_DATE IS NULL OR '" . DBDate() . "'>=ga.ASSIGNED_DATE)
			AND (ga.DUE_DATE IS NULL OR '" . DBDate() . "'>=ga.DUE_DATE)
			OR '" . DBDate() . "'>(SELECT END_DATE FROM school_marking_periods WHERE MARKING_PERIOD_ID=ga.MARKING_PERIOD_ID)
		THEN 'Y' ELSE NULL END AS DUE
		FROM gradebook_assignments ga
		JOIN gradebook_assignment_types gat ON gat.ASSIGNMENT_TYPE_ID=ga.ASSIGNMENT_TYPE_ID
		WHERE ga.STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND (ga.COURSE_ID='" . (int) $section['COURSE_ID'] . "' OR ga.COURSE_PERIOD_ID='" . UserCoursePeriod() . "')
		AND ga.MARKING_PERIOD_ID='" . UserMP() . "'
		ORDER BY ga." . DBEscapeIdentifier( $sorting ) . ",ga.ASSIGNMENT_ID,ga.TITLE" );

	$assignments = [];

	foreach ( (array) $assignments_RET as $assignment )
	{
		$assignments[ (int) $assignment['ASSIGNMENT_ID'] ] = $assignment;
	}

	return $assignments;
}
