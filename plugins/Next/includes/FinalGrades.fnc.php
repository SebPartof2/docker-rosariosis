<?php
/**
 * Final grades: report card grades and comments, as modules/Grades/InputFinalGrades.php does
 *
 * Same grade rows (student_report_card_grades: letter, percent, GPA, credits),
 * same edit rule (grade posting dates, or "Teachers can edit final grades"),
 * same "grades completed" flag and class rank update. Next also returns the
 * grade book's calculated grade for each student, to fill the grades in one click.
 * Not in Next: report card comment codes (open the classic screen for those).
 *
 * Requires Section.fnc.php and Gradebook.fnc.php.
 *
 * @package Next plugin
 */

require_once 'ProgramFunctions/_makeLetterGrade.fnc.php';
require_once 'ProgramFunctions/_makePercentGrade.fnc.php';
require_once 'modules/Grades/includes/ClassRank.inc.php';
require_once 'modules/Grades/includes/FinalGrades.inc.php';

/**
 * Final grades of a section for a grading period
 *
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Marking period ID, 0 for the current quarter.
 *
 * @return array
 */
function NextFinalGrades( $course_period_id, $mp_id = 0 )
{
	$section = _nextFinalGradesSection( $course_period_id );

	$periods = _nextFinalGradesPeriods( $section );

	$mp = _nextFinalGradesPeriod( $periods, $mp_id );

	$mp_id = $mp['id'];

	$scale = _nextFinalGradesScale( $section );

	$current_RET = DBGet( "SELECT STUDENT_ID,REPORT_CARD_GRADE_ID,GRADE_PERCENT,GRADE_LETTER,COMMENT
		FROM student_report_card_grades
		WHERE COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
		AND MARKING_PERIOD_ID='" . $mp_id . "'", [], [ 'STUDENT_ID' ] );

	// The grade book's grade, as InputFinalGrades.php's "Get Gradebook Grades".
	if ( in_array( $mp['type'], [ 'QTR', 'PRO' ], true ) )
	{
		$calculated = FinalGradesQtrOrProCalculate( UserCoursePeriod(), $mp_id );
	}
	else
	{
		$calculated = FinalGradesSemOrFYCalculate( UserCoursePeriod(), $mp_id, 'continue' );
	}

	$students = [];

	foreach ( (array) NextApiRoster( DBDate() ) as $student )
	{
		$student_id = (int) $student['STUDENT_ID'];

		$current = issetVal( $current_RET[ $student_id ][1], [] );

		$calc = issetVal( $calculated[ $student_id ][1], [] );

		$students[] = [
			'studentId' => $student_id,
			'name' => $student['FULL_NAME'],
			'lastName' => $student['LAST_NAME'],
			'firstName' => $student['FIRST_NAME'],
			'middleName' => (string) $student['MIDDLE_NAME'],
			'nameSuffix' => (string) $student['NAME_SUFFIX'],
			'grade' => $student['GRADE_SHORT'],
			'gradeId' => ! empty( $current['REPORT_CARD_GRADE_ID'] ) ? (int) $current['REPORT_CARD_GRADE_ID'] : null,
			'percent' => isset( $current['GRADE_PERCENT'] ) && $current['GRADE_PERCENT'] !== '' ? (float) $current['GRADE_PERCENT'] : null,
			'comment' => (string) issetVal( $current['COMMENT'], '' ),
			'calculated' => ! empty( $calc['REPORT_CARD_GRADE_ID'] ) ? [
				'gradeId' => (int) $calc['REPORT_CARD_GRADE_ID'],
				'percent' => isset( $calc['GRADE_PERCENT'] ) && $calc['GRADE_PERCENT'] !== null ? (float) $calc['GRADE_PERCENT'] : null,
			] : null,
		];
	}

	$letter_percent = (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' );

	return [
		'section' => NextApiSectionPayload( $section ),
		'markingPeriod' => $mp,
		'markingPeriods' => array_values( $periods ),
		'editable' => _nextFinalGradesEditable( $mp_id ),
		'completed' => _nextFinalGradesCompleted( $mp_id ),
		'showPercent' => $letter_percent >= 0,
		'showLetter' => $letter_percent <= 0,
		'grades' => array_values( array_map( function( $grade )
		{
			return [
				'id' => (int) $grade['ID'],
				'title' => $grade['TITLE'],
				'gpa' => $grade['WEIGHTED_GP'] === null ? null : (float) $grade['WEIGHTED_GP'],
				'comment' => $grade['COMMENT'],
			];
		}, $scale ) ),
		'students' => $students,
	];
}

/**
 * Save final grades
 *
 * Body: { coursePeriodId, markingPeriodId, grades: [ { studentId, gradeId, percent, comment? } ] }
 * percent "" and gradeId null clear the grade. A percent without gradeId gets
 * its letter from the grading scale; a gradeId without percent gets the scale's percent.
 *
 * @param array $body Request body.
 *
 * @return array Fresh final grades payload.
 */
function NextFinalGradesSave( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextFinalGradesSection( $course_period_id );

	$periods = _nextFinalGradesPeriods( $section );

	$mp = _nextFinalGradesPeriod( $periods, (int) issetVal( $body['markingPeriodId'] ) );

	$mp_id = $mp['id'];

	if ( ! _nextFinalGradesEditable( $mp_id ) )
	{
		NextApiSend( 403, [ 'error' => 'not_editable' ] );
	}

	$entries = issetVal( $body['grades'], [] );

	if ( ! is_array( $entries ) || ! $entries )
	{
		NextApiSend( 400, [ 'error' => 'no_grades' ] );
	}

	$scale = _nextFinalGradesScale( $section );

	$course = DBGet( "SELECT c.TITLE AS COURSE_NAME,cp.MP,cp.DOES_CLASS_RANK AS CLASS_RANK,c.CREDIT_HOURS,
		credit('" . UserCoursePeriod() . "','" . $mp_id . "') AS CREDITS
		FROM course_periods cp,courses c
		WHERE cp.COURSE_ID=c.COURSE_ID
		AND cp.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );

	$course = $course[1];

	// Security (as InputFinalGrades.php, #377): only students scheduled in the section.
	$scheduled_RET = DBGet( "SELECT DISTINCT STUDENT_ID
		FROM schedule
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );

	$scheduled = array_flip( array_map( 'intval', array_column( (array) $scheduled_RET, 'STUDENT_ID' ) ) );

	$current_RET = DBGet( "SELECT STUDENT_ID
		FROM student_report_card_grades
		WHERE COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
		AND MARKING_PERIOD_ID='" . $mp_id . "'", [], [ 'STUDENT_ID' ] );

	$rows = [];

	foreach ( $entries as $entry )
	{
		$student_id = (int) issetVal( $entry['studentId'] );

		if ( ! isset( $scheduled[ $student_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'student_not_in_section', 'studentId' => $student_id ] );
		}

		$columns = [];

		if ( array_key_exists( 'gradeId', $entry ) || array_key_exists( 'percent', $entry ) )
		{
			$columns = _nextFinalGradeColumns(
				issetVal( $entry['gradeId'] ),
				trim( (string) issetVal( $entry['percent'], '' ), " %" ),
				$scale,
				$mp,
				$course,
				$student_id
			);
		}

		if ( array_key_exists( 'comment', $entry ) )
		{
			$columns['COMMENT'] = NextApiText( $entry['comment'], 500 );
		}

		if ( $columns )
		{
			$rows[ $student_id ] = $columns;
		}
	}

	db_trans_start();

	foreach ( $rows as $student_id => $columns )
	{
		$columns['CLASS_RANK'] = $course['CLASS_RANK'];

		if ( ! empty( $current_RET[ $student_id ] ) )
		{
			DBUpdate(
				'student_report_card_grades',
				$columns,
				[
					'STUDENT_ID' => $student_id,
					'COURSE_PERIOD_ID' => UserCoursePeriod(),
					'MARKING_PERIOD_ID' => $mp_id,
					'SYEAR' => UserSyear(),
					'SCHOOL_ID' => UserSchool(),
				]
			);
		}
		elseif ( ! empty( $columns['REPORT_CARD_GRADE_ID'] ) || issetVal( $columns['COMMENT'], '' ) !== '' )
		{
			DBInsert(
				'student_report_card_grades',
				[
					'SYEAR' => UserSyear(),
					'SCHOOL_ID' => UserSchool(),
					'STUDENT_ID' => $student_id,
					'COURSE_PERIOD_ID' => UserCoursePeriod(),
					'MARKING_PERIOD_ID' => $mp_id,
					'COURSE_TITLE' => DBEscapeString( $course['COURSE_NAME'] ),
					'CREDIT_ATTEMPTED' => $course['CREDITS'],
					'CREDIT_HOURS' => $course['CREDIT_HOURS'],
				] + $columns
			);
		}
	}

	db_trans_commit();

	ClassRankCalculateAddMP( $mp_id );

	// Completed when every student on the roster has a grade.
	// (InputFinalGrades.php looks at the last student saved only.)
	$graded = DBGet( "SELECT STUDENT_ID
		FROM student_report_card_grades
		WHERE COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
		AND MARKING_PERIOD_ID='" . $mp_id . "'
		AND REPORT_CARD_GRADE_ID IS NOT NULL", [], [ 'STUDENT_ID' ] );

	$completed = true;

	foreach ( (array) NextApiRoster( DBDate() ) as $student )
	{
		if ( empty( $graded[ $student['STUDENT_ID'] ] ) )
		{
			$completed = false;

			break;
		}
	}

	if ( $completed && ! _nextFinalGradesCompleted( $mp_id ) )
	{
		DBInsert( 'grades_completed', [
			'STAFF_ID' => User( 'STAFF_ID' ),
			'MARKING_PERIOD_ID' => $mp_id,
			'COURSE_PERIOD_ID' => UserCoursePeriod(),
		] );
	}
	elseif ( ! $completed && _nextFinalGradesCompleted( $mp_id ) )
	{
		DBQuery( "DELETE FROM grades_completed
			WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'
			AND MARKING_PERIOD_ID='" . $mp_id . "'
			AND COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );
	}

	return NextFinalGrades( $course_period_id, $mp_id );
}

/**
 * Grade columns of a student_report_card_grades row (InputFinalGrades.php save logic)
 *
 * @param mixed  $grade_id   Report card grade ID or null.
 * @param string $percent    Percent or ''.
 * @param array  $scale      Grading scale, by ID.
 * @param array  $mp         Marking period.
 * @param array  $course     Course row (MP, CREDITS, COURSE_NAME).
 * @param int    $student_id Student ID, for errors.
 *
 * @return array Columns.
 */
function _nextFinalGradeColumns( $grade_id, $percent, $scale, $mp, $course, $student_id )
{
	$grade_id = $grade_id ? (int) $grade_id : 0;

	if ( $grade_id && empty( $scale[ $grade_id ] ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_grade', 'studentId' => $student_id ] );
	}

	if ( $percent !== '' )
	{
		if ( ! is_numeric( $percent ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_percent', 'studentId' => $student_id ] );
		}

		$percent = max( 0, min( 999.9, (float) $percent ) );

		if ( ! $grade_id )
		{
			$grade_id = (int) _makeLetterGrade( $percent / 100, UserCoursePeriod(), 0, 'ID' );

			if ( ! $grade_id )
			{
				NextApiSend( 400, [ 'error' => 'no_grade_for_percent', 'studentId' => $student_id ] );
			}
		}
	}
	elseif ( $grade_id )
	{
		// @since RosarioSIS 12.2 No percent for a grade without GPA value: N/A final grade.
		$percent = $scale[ $grade_id ]['WEIGHTED_GP'] === null ? null : _makePercentGrade( $grade_id, UserCoursePeriod() );
	}

	if ( ! $grade_id )
	{
		// Clear the grade.
		return [
			'GRADE_PERCENT' => '',
			'REPORT_CARD_GRADE_ID' => '',
			'GRADE_LETTER' => '',
			'WEIGHTED_GP' => '',
			'UNWEIGHTED_GP' => '',
			'GP_SCALE' => '',
			'COURSE_TITLE' => DBEscapeString( $course['COURSE_NAME'] ),
			'CREDIT_ATTEMPTED' => $course['CREDITS'],
			'CREDIT_EARNED' => '0',
		];
	}

	$grade = $scale[ $grade_id ];

	$weighted = $grade['WEIGHTED_GP'];

	if ( $mp['type'] === 'FY'
		&& $course['MP'] !== 'FY'
		&& $weighted !== null )
	{
		// Year grade of a shorter course: weighted GPA from the percent.
		$weighted = $percent / 100 * $grade['GP_SCALE'];
	}

	return [
		'GRADE_PERCENT' => $percent === null ? '' : (string) $percent,
		'REPORT_CARD_GRADE_ID' => $grade_id,
		'GRADE_LETTER' => DBEscapeString( $grade['TITLE'] ),
		'WEIGHTED_GP' => $weighted,
		'UNWEIGHTED_GP' => $grade['UNWEIGHTED_GP'],
		'GP_SCALE' => $grade['GP_SCALE'],
		'COURSE_TITLE' => DBEscapeString( $course['COURSE_NAME'] ),
		'CREDIT_ATTEMPTED' => $course['CREDITS'],
		'CREDIT_EARNED' => ( (float) $weighted && $weighted >= $grade['GP_PASSING_VALUE'] ? $course['CREDITS'] : '0' ),
	];
}

/**
 * Section the teacher enters final grades for
 *
 * @param int $course_period_id Course period ID.
 *
 * @return array Section row.
 */
function _nextFinalGradesSection( $course_period_id )
{
	if ( ! AllowUse( 'Grades/InputFinalGrades.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$section = NextApiSection( $course_period_id );

	if ( ! $section['GRADE_SCALE_ID'] )
	{
		NextApiSend( 409, [ 'error' => 'no_gradebook' ] );
	}

	return $section;
}

/**
 * Grading periods of the section: marking periods that take grades
 * (DOES_GRADES), within the section's own marking period, plus the current quarter.
 *
 * @param array $section Section row.
 *
 * @return array [ id => { id, title, shortName, type, startDate, endDate, postStart, postEnd } ]
 */
function _nextFinalGradesPeriods( $section )
{
	$periods_RET = DBGet( "SELECT mp.MARKING_PERIOD_ID,mp.TITLE,mp.SHORT_NAME,mp.MP,mp.START_DATE,mp.END_DATE,
		mp.POST_START_DATE,mp.POST_END_DATE
		FROM school_marking_periods mp,school_marking_periods cpmp
		WHERE cpmp.MARKING_PERIOD_ID='" . (int) $section['MARKING_PERIOD_ID'] . "'
		AND mp.SYEAR='" . UserSyear() . "'
		AND mp.SCHOOL_ID='" . UserSchool() . "'
		AND (mp.DOES_GRADES='Y' OR mp.MARKING_PERIOD_ID='" . (int) UserMP() . "')
		AND mp.START_DATE>=cpmp.START_DATE
		AND mp.END_DATE<=cpmp.END_DATE
		ORDER BY mp.START_DATE,mp.END_DATE DESC" );

	$periods = [];

	foreach ( (array) $periods_RET as $mp )
	{
		$periods[ (int) $mp['MARKING_PERIOD_ID'] ] = [
			'id' => (int) $mp['MARKING_PERIOD_ID'],
			'title' => $mp['TITLE'],
			'shortName' => $mp['SHORT_NAME'],
			'type' => $mp['MP'],
			'startDate' => $mp['START_DATE'],
			'endDate' => $mp['END_DATE'],
			'postStart' => $mp['POST_START_DATE'],
			'postEnd' => $mp['POST_END_DATE'],
		];
	}

	return $periods;
}

/**
 * Requested grading period, checked; defaults to the current quarter
 *
 * @param array $periods Grading periods.
 * @param int   $mp_id   Requested ID, 0 for the current quarter.
 *
 * @return array Period.
 */
function _nextFinalGradesPeriod( $periods, $mp_id )
{
	$mp_id = $mp_id ? (int) $mp_id : (int) UserMP();

	if ( empty( $periods[ $mp_id ] ) )
	{
		NextApiSend( $periods ? 400 : 409, [ 'error' => $periods ? 'bad_marking_period' : 'no_grading_period' ] );
	}

	return $periods[ $mp_id ];
}

/**
 * Grading scale of the section, by ID, best grade first
 *
 * @param array $section Section row.
 *
 * @return array
 */
function _nextFinalGradesScale( $section )
{
	$scale_RET = DBGet( "SELECT rcg.ID,rcg.TITLE,rcg.GPA_VALUE AS WEIGHTED_GP,rcg.UNWEIGHTED_GP,
		rcg.COMMENT,gs.GP_SCALE,gs.GP_PASSING_VALUE
		FROM report_card_grades rcg,report_card_grade_scales gs
		WHERE rcg.GRADE_SCALE_ID=gs.ID
		AND rcg.SYEAR='" . UserSyear() . "'
		AND rcg.SCHOOL_ID='" . UserSchool() . "'
		AND rcg.GRADE_SCALE_ID='" . (int) $section['GRADE_SCALE_ID'] . "'
		ORDER BY rcg.BREAK_OFF IS NULL,rcg.BREAK_OFF DESC,rcg.SORT_ORDER IS NULL,rcg.SORT_ORDER" );

	$scale = [];

	foreach ( (array) $scale_RET as $grade )
	{
		$scale[ (int) $grade['ID'] ] = $grade;
	}

	return $scale;
}

/**
 * Teacher can enter final grades for the period (InputFinalGrades.php rule)
 * During its grade posting dates; or, when "Teachers can edit final grades" is on,
 * any time after posting starts.
 *
 * @param int $mp_id Marking period ID.
 *
 * @return bool
 */
function _nextFinalGradesEditable( $mp_id )
{
	$post_start = GetMP( $mp_id, 'POST_START_DATE' );

	$post_end = GetMP( $mp_id, 'POST_END_DATE' );

	if ( $post_start && DBDate() >= $post_start && DBDate() <= $post_end )
	{
		return true;
	}

	return ProgramConfig( 'grades', 'GRADES_TEACHER_ALLOW_EDIT' )
		&& ( ! $post_start || $post_start <= DBDate() );
}

/**
 * Grades marked complete for the period (grades_completed)
 *
 * @param int $mp_id Marking period ID.
 *
 * @return bool
 */
function _nextFinalGradesCompleted( $mp_id )
{
	return (bool) DBGetOne( "SELECT 1
		FROM grades_completed
		WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND MARKING_PERIOD_ID='" . (int) $mp_id . "'
		AND COURSE_PERIOD_ID='" . UserCoursePeriod() . "'" );
}
