<?php
/**
 * Take Attendance: read and save, as modules/Attendance/TakeAttendance.php does
 *
 * - codes are the teacher codes (TYPE 'teacher') of the category;
 * - a student with no teacher code yet shows a preselected code: the office's
 *   code when the office already entered one (mapped to the teacher code with the
 *   same state), else the default code. Saving saves every student, so unmarked
 *   students get the preselected code, as in RosarioSIS;
 * - an office (ADMIN='Y') code is kept: the teacher's code goes to
 *   ATTENDANCE_TEACHER_CODE only;
 * - the teacher can edit in the current quarter (or its grade posting period),
 *   within the ATTENDANCE_EDIT_DAYS_BEFORE / _AFTER window.
 *
 * @package Next plugin
 */

require_once 'modules/Attendance/includes/UpdateAttendanceDaily.fnc.php';

/**
 * Attendance payload
 *
 * @param int    $course_period_id Course period ID.
 * @param string $date             ISO date.
 * @param int    $period_id        School period ID (optional: the section's first meeting period).
 * @param int    $table            Category: 0 for attendance, else attendance_code_categories ID.
 *
 * @return array
 */
function NextAttendance( $course_period_id, $date, $period_id = 0, $table = 0 )
{
	$section = NextApiSection( $course_period_id );

	$ctx = _nextAttendanceContext( $section, $date, $period_id, $table );

	$payload = [
		'section' => NextApiSectionPayload( $section ),
		'date' => $date,
		'today' => DBDate(),
		'periodId' => $ctx['period_id'],
		'periods' => $ctx['periods'],
		'categoryId' => $ctx['table'],
		'categories' => $ctx['categories'],
		'canTake' => ! $ctx['warnings'],
		'warnings' => $ctx['warnings'],
		'editable' => false,
		'taken' => false,
		'codes' => [],
		'students' => [],
	];

	if ( $ctx['warnings'] )
	{
		return $payload;
	}

	$codes = _nextAttendanceCodes( $ctx['table'] );

	$current = _nextAttendanceCurrent( $date, $ctx['period_id'], $ctx['table'] );

	$office_codes = _nextOfficeCodes();

	$students = [];

	foreach ( (array) NextApiRoster( $date ) as $student )
	{
		$student_id = (int) $student['STUDENT_ID'];

		$row = issetVal( $current[ $student_id ][1], [] );

		$teacher_code = ! empty( $row['ATTENDANCE_TEACHER_CODE'] ) ? (int) $row['ATTENDANCE_TEACHER_CODE'] : null;

		$office = null;

		if ( ! empty( $row['ATTENDANCE_CODE'] )
			&& issetVal( $row['ADMIN'] ) === 'Y' )
		{
			$office_code = issetVal( $office_codes[ (int) $row['ATTENDANCE_CODE'] ], [] );

			$office = [
				'codeId' => (int) $row['ATTENDANCE_CODE'],
				'shortName' => issetVal( $office_code['SHORT_NAME'] ),
				'title' => issetVal( $office_code['TITLE'] ),
				'stateCode' => issetVal( $office_code['STATE_CODE'] ),
				'comment' => issetVal( $row['ATTENDANCE_REASON'] ),
			];
		}

		$preselected = null;

		$preselected_from = null;

		if ( ! $teacher_code )
		{
			if ( $office )
			{
				$preselected = _nextCodeForState( $codes, $office['stateCode'] );

				$preselected_from = $preselected ? 'office' : null;
			}

			if ( ! $preselected )
			{
				$preselected = _nextDefaultCode( $codes );

				$preselected_from = $preselected ? 'default' : null;
			}
		}

		$students[] = [
			'studentId' => $student_id,
			'name' => $student['FULL_NAME'],
			'lastName' => $student['LAST_NAME'],
			'firstName' => $student['FIRST_NAME'],
			'middleName' => (string) $student['MIDDLE_NAME'],
			'nameSuffix' => (string) $student['NAME_SUFFIX'],
			'grade' => $student['GRADE_SHORT'],
			'codeId' => $teacher_code,
			'preselectedCodeId' => $preselected,
			'preselectedFrom' => $preselected_from,
			'comment' => issetVal( $row['COMMENT'], '' ),
			'office' => $office,
			'dailyComment' => issetVal( $row['DAILY_COMMENT'] ),
		];
	}

	$payload['editable'] = _nextAttendanceEditable( $date );
	$payload['taken'] = _nextAttendanceCompleted( $date, $ctx['period_id'], $ctx['table'] );
	$payload['codes'] = array_values( array_map( function( $code )
	{
		return [
			'id' => (int) $code['ID'],
			'title' => $code['TITLE'],
			'shortName' => $code['SHORT_NAME'],
			'stateCode' => $code['STATE_CODE'],
			'default' => $code['DEFAULT_CODE'] === 'Y',
		];
	}, $codes ) );
	$payload['students'] = $students;

	return $payload;
}

/**
 * Save attendance
 *
 * Body: { coursePeriodId, date, periodId, categoryId, entries: [ { studentId, codeId, comment } ] }
 *
 * @param array $body  Request body.
 * @param bool  $fresh Return the fresh payload (false: null, for batches).
 *
 * @return array|null Fresh attendance payload.
 */
function NextAttendanceSave( $body, $fresh = true )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$date = (string) issetVal( $body['date'] );

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	$section = NextApiSection( $course_period_id );

	$ctx = _nextAttendanceContext( $section, $date, (int) issetVal( $body['periodId'] ), (int) issetVal( $body['categoryId'] ) );

	if ( $ctx['warnings'] )
	{
		NextApiSend( 409, [ 'error' => 'cannot_take', 'warnings' => $ctx['warnings'] ] );
	}

	if ( ! _nextAttendanceEditable( $date ) )
	{
		NextApiSend( 403, [ 'error' => 'not_editable' ] );
	}

	$entries = issetVal( $body['entries'], [] );

	if ( ! is_array( $entries ) || ! $entries )
	{
		NextApiSend( 400, [ 'error' => 'no_entries' ] );
	}

	$codes = _nextAttendanceCodes( $ctx['table'] );

	// Security: only the section's students (TakeAttendance.php fix #377).
	$roster = [];

	foreach ( (array) NextApiRoster( $date ) as $student )
	{
		$roster[ (int) $student['STUDENT_ID'] ] = true;
	}

	$clean = [];

	foreach ( $entries as $entry )
	{
		$student_id = (int) issetVal( $entry['studentId'] );

		$code_id = (int) issetVal( $entry['codeId'] );

		if ( empty( $roster[ $student_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'student_not_in_section', 'studentId' => $student_id ] );
		}

		if ( empty( $codes[ $code_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_code', 'studentId' => $student_id ] );
		}

		$comment = isset( $entry['comment'] ) ? NextApiText( $entry['comment'], 100 ) : null;

		$clean[ $student_id ] = [ $code_id, $comment ];
	}

	$table_name = $ctx['table'] === 0 ? 'attendance_period' : 'lunch_period';

	$period_id = $ctx['period_id'];

	$qtr_id = GetCurrentMP( 'QTR', $date, false );

	$current = _nextAttendanceCurrent( $date, $period_id, $ctx['table'] );

	NextTransStart();

	foreach ( $clean as $student_id => list( $code_id, $comment ) )
	{
		if ( ! empty( $current[ $student_id ] ) )
		{
			$columns = [
				'ATTENDANCE_TEACHER_CODE' => $code_id,
				'COURSE_PERIOD_ID' => UserCoursePeriod(),
			];

			// Keep the office's code.
			if ( $current[ $student_id ][1]['ADMIN'] !== 'Y'
				|| empty( $current[ $student_id ][1]['ATTENDANCE_CODE'] ) )
			{
				$columns['ATTENDANCE_CODE'] = $code_id;
			}

			if ( $comment !== null )
			{
				$columns['COMMENT'] = $comment;
			}

			DBUpdate(
				$table_name,
				$columns,
				[
					'STUDENT_ID' => $student_id,
					'SCHOOL_DATE' => $date,
					'PERIOD_ID' => $period_id,
				] + ( $ctx['table'] === 0 ? [] : [ 'TABLE_NAME' => $ctx['table'] ] )
			);
		}
		else
		{
			$columns = [
				'STUDENT_ID' => $student_id,
				'SCHOOL_DATE' => $date,
				'PERIOD_ID' => $period_id,
				'MARKING_PERIOD_ID' => (int) $qtr_id,
				'COURSE_PERIOD_ID' => UserCoursePeriod(),
				'ATTENDANCE_CODE' => $code_id,
				'ATTENDANCE_TEACHER_CODE' => $code_id,
				'COMMENT' => (string) $comment,
			];

			if ( $ctx['table'] !== 0 )
			{
				$columns['TABLE_NAME'] = $ctx['table'];
			}

			DBInsert( $table_name, $columns );
		}

		if ( $ctx['table'] === 0 )
		{
			UpdateAttendanceDaily( $student_id, $date );
		}
	}

	if ( ! _nextAttendanceCompleted( $date, $period_id, $ctx['table'] ) )
	{
		DBInsert(
			'attendance_completed',
			[
				'STAFF_ID' => User( 'STAFF_ID' ),
				'SCHOOL_DATE' => $date,
				'PERIOD_ID' => $period_id,
				'TABLE_NAME' => $ctx['table'],
			]
		);

		do_action( 'Attendance/TakeAttendance.php|insert_attendance' );
	}
	else
	{
		do_action( 'Attendance/TakeAttendance.php|update_attendance' );
	}

	NextTransCommit();

	return $fresh ? NextAttendance( $course_period_id, $date, $period_id, $ctx['table'] ) : null;
}

/**
 * Period, category and "can take attendance" checks for a section and date
 *
 * @param array  $section   Section row.
 * @param string $date      ISO date.
 * @param int    $period_id Requested school period ID, or 0.
 * @param int    $table     Requested category, 0 for attendance.
 *
 * @return array period_id, periods, table, categories, warnings.
 */
function _nextAttendanceContext( $section, $date, $period_id, $table )
{
	if ( ! AllowUse( 'Attendance/TakeAttendance.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$periods_RET = DBGet( "SELECT sp.PERIOD_ID,sp.TITLE,sp.SHORT_NAME,sp.BLOCK,cpsp.DAYS,cp.CALENDAR_ID
		FROM course_period_school_periods cpsp
		JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=cpsp.COURSE_PERIOD_ID
		WHERE cpsp.COURSE_PERIOD_ID='" . (int) $section['COURSE_PERIOD_ID'] . "'
		ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER,sp.TITLE" );

	$periods = [];

	foreach ( (array) $periods_RET as $period )
	{
		$periods[ (int) $period['PERIOD_ID'] ] = $period;
	}

	if ( ! $period_id || empty( $periods[ $period_id ] ) )
	{
		$period_id = $periods ? (int) key( $periods ) : 0;
	}

	$categories = [];

	$does = (string) $section['DOES_ATTENDANCE'];

	if ( mb_strpos( $does, ',0,' ) !== false )
	{
		$categories[] = [ 'id' => 0, 'title' => _( 'Attendance' ) ];
	}

	$categories_RET = DBGet( "SELECT ID,TITLE
		FROM attendance_code_categories
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	foreach ( (array) $categories_RET as $category )
	{
		if ( mb_strpos( $does, ',' . $category['ID'] . ',' ) !== false )
		{
			$categories[] = [ 'id' => (int) $category['ID'], 'title' => ParseMLField( $category['TITLE'] ) ];
		}
	}

	$category_ids = array_column( $categories, 'id' );

	if ( ! in_array( $table, $category_ids, true ) )
	{
		$table = $category_ids ? $category_ids[0] : 0;
	}

	$warnings = [];

	if ( ! $categories )
	{
		$warnings[] = _( 'You cannot take attendance for this course period.' );
	}
	else
	{
		$qtr_id = GetCurrentMP( 'QTR', $date, false );

		$calendar_day = DBGet( "SELECT BLOCK
			FROM attendance_calendar
			WHERE SCHOOL_DATE='" . $date . "'
			AND SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND CALENDAR_ID='" . (int) $section['CALENDAR_ID'] . "'" );

		// Section's marking period must cover the date (any MP type but PRO).
		$in_mp = (bool) DBGetOne( "SELECT 1
			FROM school_marking_periods
			WHERE MARKING_PERIOD_ID='" . (int) $section['MARKING_PERIOD_ID'] . "'
			AND MP<>'PRO'
			AND '" . $date . "' BETWEEN START_DATE AND END_DATE" );

		$meets = $calendar_day && $in_mp && $period_id
			&& _nextSectionMeets(
				$periods[ $period_id ],
				$calendar_day[1],
				$qtr_id,
				$date
			);

		if ( ! $meets )
		{
			$warnings[] = _( 'You cannot take attendance for this period on this day.' );
		}

		if ( ! $qtr_id )
		{
			$warnings[] = _( 'The selected date is not in a school quarter.' );
		}
	}

	return [
		'period_id' => $period_id,
		'periods' => array_values( array_map( function( $period )
		{
			return [
				'id' => (int) $period['PERIOD_ID'],
				'title' => $period['TITLE'],
				'shortName' => $period['SHORT_NAME'],
			];
		}, $periods ) ),
		'table' => $table,
		'categories' => $categories,
		'warnings' => $warnings,
	];
}

/**
 * Teacher can edit attendance for the date (TakeAttendance.php rule)
 *
 * @param string $date ISO date.
 *
 * @return bool
 */
function _nextAttendanceEditable( $date )
{
	$qtr_id = GetCurrentMP( 'QTR', $date, false );

	$current_qtr_id = GetCurrentMP( 'QTR', DBDate(), false );

	$time = strtotime( DBDate() );

	$before = ProgramConfig( 'attendance', 'ATTENDANCE_EDIT_DAYS_BEFORE' );

	$after = ProgramConfig( 'attendance', 'ATTENDANCE_EDIT_DAYS_AFTER' );

	return ( $current_qtr_id && $qtr_id == $current_qtr_id
			|| GetMP( $qtr_id, 'POST_START_DATE' ) && DBDate() <= GetMP( $qtr_id, 'POST_END_DATE' ) )
		&& ( ! $before || strtotime( $date ) <= $time + $before * 86400 )
		&& ( ! $after || strtotime( $date ) >= $time - $after * 86400 );
}

/**
 * Teacher codes of the category, by ID, in RosarioSIS order
 *
 * @param int $table Category.
 *
 * @return array
 */
function _nextAttendanceCodes( $table )
{
	$codes_RET = DBGet( "SELECT ID,TITLE,SHORT_NAME,DEFAULT_CODE,STATE_CODE
		FROM attendance_codes
		WHERE SCHOOL_ID='" . UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'
		AND TYPE='teacher'
		AND TABLE_NAME='" . (int) $table . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER" );

	$codes = [];

	foreach ( (array) $codes_RET as $code )
	{
		$code['TITLE'] = ParseMLField( $code['TITLE'] );

		$codes[ (int) $code['ID'] ] = $code;
	}

	return $codes;
}

/**
 * All codes of the school, by ID (to show the office's code)
 *
 * @return array
 */
function _nextOfficeCodes()
{
	$codes_RET = DBGet( "SELECT ID,TITLE,SHORT_NAME,STATE_CODE
		FROM attendance_codes
		WHERE SCHOOL_ID='" . UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'" );

	$codes = [];

	foreach ( (array) $codes_RET as $code )
	{
		$code['TITLE'] = ParseMLField( $code['TITLE'] );

		$codes[ (int) $code['ID'] ] = $code;
	}

	return $codes;
}

/**
 * First teacher code with the given state (P, A or H)
 *
 * @param array  $codes Teacher codes.
 * @param string $state State code.
 *
 * @return int|null
 */
function _nextCodeForState( $codes, $state )
{
	foreach ( $codes as $id => $code )
	{
		if ( $state && $code['STATE_CODE'] === $state )
		{
			return $id;
		}
	}

	return null;
}

/**
 * Default teacher code
 *
 * @param array $codes Teacher codes.
 *
 * @return int|null
 */
function _nextDefaultCode( $codes )
{
	foreach ( $codes as $id => $code )
	{
		if ( $code['DEFAULT_CODE'] === 'Y' )
		{
			return $id;
		}
	}

	return null;
}

/**
 * Saved attendance rows for the date and period, by student ID
 *
 * @param string $date      ISO date.
 * @param int    $period_id School period ID.
 * @param int    $table     Category.
 *
 * @return array
 */
function _nextAttendanceCurrent( $date, $period_id, $table )
{
	$table_name = $table === 0 ? 'attendance_period' : 'lunch_period';

	return DBGet( "SELECT ATTENDANCE_TEACHER_CODE,ATTENDANCE_CODE,STUDENT_ID,ADMIN,COMMENT,ATTENDANCE_REASON,
		(SELECT COMMENT
			FROM attendance_day
			WHERE STUDENT_ID=t.STUDENT_ID
			AND SCHOOL_DATE='" . $date . "') AS DAILY_COMMENT
		FROM " . DBEscapeIdentifier( $table_name ) . " t
		WHERE SCHOOL_DATE='" . $date . "'
		AND PERIOD_ID='" . (int) $period_id . "'" .
		( $table === 0 ? '' : " AND TABLE_NAME='" . (int) $table . "'" ), [], [ 'STUDENT_ID' ] );
}

/**
 * Attendance taken by the (main) teacher for the date, period and category
 *
 * @param string $date      ISO date.
 * @param int    $period_id School period ID.
 * @param int    $table     Category.
 *
 * @return bool
 */
function _nextAttendanceCompleted( $date, $period_id, $table )
{
	return (bool) DBGetOne( "SELECT 1
		FROM attendance_completed
		WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND SCHOOL_DATE='" . $date . "'
		AND PERIOD_ID='" . (int) $period_id . "'
		AND TABLE_NAME='" . (int) $table . "'" );
}
