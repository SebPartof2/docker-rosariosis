<?php
/**
 * Teacher MCP: office attendance tools (administrators)
 *
 * The office's side of attendance, as Attendance > Add Absences does it: an
 * office code (ADMIN='Y') for chosen periods and school days, for any students
 * of the school. The teacher's own entry is kept (ATTENDANCE_TEACHER_CODE) and
 * the office code wins, as in RosarioSIS. Daily attendance is recalculated.
 *
 * Only the periods a student is scheduled in, in a section that takes
 * attendance, on that day, get a code: same as Add Absences.
 *
 * These tools run as the connector's owner, who must be an administrator, with
 * their RosarioSIS permissions (Attendance > Add Absences: use to read, edit to
 * add). The connector needs the "Add office absences" permission
 * (CAN_OFFICE_ATTENDANCE).
 *
 * @package Teacher MCP plugin
 */

// UpdateAttendanceDaily(): loaded with Next's Attendance.fnc.php (mcp.php).

/**
 * Office attendance tool definitions, merged into TeacherMcpTools()
 *
 * @return array
 */
function TeacherMcpOfficeAttendanceTools()
{
	$student = [ 'type' => 'integer', 'description' => 'Student ID, from find_attendance_students.' ];

	return [
		'get_office_attendance_options' => [
			'title' => 'Office attendance options',
			'description' => 'Attendance codes (code_id, state: A absent, P present, H half day), the periods that take attendance (period_id), today\'s date and the school year\'s dates. Call before add_office_absences.',
			'teacher' => false,
			'owner' => 'office_attendance',
			'write' => null,
			'properties' => [],
			'required' => [],
			'callback' => 'TeacherMcpToolOfficeAttendanceOptions',
		],
		'find_attendance_students' => [
			'title' => 'Find students',
			'description' => 'Students enrolled in the school today, by name, student ID and/or grade level. Without a name, lists the whole grade level (or school), at most 1000.',
			'teacher' => false,
			'owner' => 'office_attendance',
			'write' => null,
			'properties' => [
				'name' => [ 'type' => 'string', 'description' => 'Part of the first or last name, or the student ID.' ],
				'grade_level' => [ 'type' => 'string', 'description' => 'Grade level short name or title, for example "10".' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolFindAttendanceStudents',
		],
		'get_student_attendance' => [
			'title' => 'Get student attendance',
			'description' => 'A student\'s attendance per school day: the daily state (present, half day, absent) and each period\'s code, who entered it (office or teacher), the teacher\'s own entry and the reason. At most 62 days.',
			'teacher' => false,
			'owner' => 'office_attendance',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'start_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD; omit for today.' ],
				'end_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD; omit for start_date.' ],
			],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentAttendance',
		],
		'add_office_absences' => [
			'title' => 'Add office absences',
			'description' => 'Enter an office attendance code, as Attendance > Add Absences does, for students on school days: every period they are scheduled in that takes attendance (or only period_ids). It replaces the code of those periods (the teacher\'s own entry is kept underneath) and recalculates daily attendance. To correct one, add again with the right code. Returns what was marked and the daily state after.',
			'teacher' => false,
			'owner' => 'office_attendance',
			'write' => 'office_attendance',
			'destructive' => true,
			'properties' => [
				'student_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Up to 1000 students.' ],
				'dates' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'School days, YYYY-MM-DD, up to 31.' ],
				'code_id' => [ 'type' => 'integer', 'description' => 'Attendance code, from get_office_attendance_options.' ],
				'period_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Periods to mark; omit for every period of the day.' ],
				'reason' => [ 'type' => 'string', 'description' => 'Absence reason (up to 100 characters), also the day\'s comment.' ],
			],
			'required' => [ 'student_ids', 'dates', 'code_id' ],
			'callback' => 'TeacherMcpToolAddOfficeAbsences',
		],
	];
}

/**
 * Attendance codes of the school year (attendance category)
 *
 * @return array [ ID => code row ]
 */
function _teacherMcpOfficeCodes()
{
	static $codes = null;

	if ( $codes === null )
	{
		$codes = (array) DBGet( "SELECT ID,TITLE,SHORT_NAME,TYPE,STATE_CODE,DEFAULT_CODE
			FROM attendance_codes
			WHERE SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND TABLE_NAME='0'
			ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE", [], [ 'ID' ] );
	}

	return $codes;
}

/**
 * Periods that take attendance, as Add Absences lists them
 *
 * @return array [ PERIOD_ID => short name ]
 */
function _teacherMcpOfficePeriods()
{
	static $periods = null;

	if ( $periods === null )
	{
		$periods = [];

		foreach ( (array) DBGet( "SELECT COALESCE(SHORT_NAME,TITLE) AS SHORT_NAME,TITLE,PERIOD_ID
			FROM school_periods
			WHERE SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND EXISTS (SELECT 1
				FROM course_period_school_periods cpsp,course_periods cp
				WHERE cp.COURSE_PERIOD_ID=cpsp.COURSE_PERIOD_ID
				AND cpsp.PERIOD_ID=school_periods.PERIOD_ID
				AND position(',0,' IN cp.DOES_ATTENDANCE)>0)
			ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" ) as $period )
		{
			$periods[ (int) $period['PERIOD_ID'] ] = $period;
		}
	}

	return $periods;
}

/**
 * Code payload
 *
 * @param int $code_id Code ID.
 *
 * @return array|null
 */
function _teacherMcpOfficeCode( $code_id )
{
	if ( ! $code_id )
	{
		return null;
	}

	$code = issetVal( _teacherMcpOfficeCodes()[ (int) $code_id ][1] );

	return $code ? [
		'code_id' => (int) $code['ID'],
		'short_name' => $code['SHORT_NAME'],
		'title' => $code['TITLE'],
		'state' => $code['STATE_CODE'],
	] : [ 'code_id' => (int) $code_id ];
}

/**
 * Daily state payload
 *
 * @param array|null $day attendance_day row.
 *
 * @return array|null
 */
function _teacherMcpOfficeDaily( $day )
{
	if ( ! $day )
	{
		return null;
	}

	$value = (float) $day['STATE_VALUE'];

	return [
		'state' => $value >= 1 ? 'present' : ( $value > 0 ? 'half day' : 'absent' ),
		'minutes_present' => $day['MINUTES_PRESENT'] === null ? null : (int) $day['MINUTES_PRESENT'],
		'comment' => (string) $day['COMMENT'],
	];
}

/**
 * Sections a student attends on a day, that take attendance, by period
 *
 * Same query as Attendance > Add Absences (days of the week, or numbered
 * rotation days; block periods).
 *
 * @param int    $student_id Student ID.
 * @param string $date       ISO date.
 * @param array  $period_ids Period IDs.
 * @param string $all_mp     Quarter and its parents, as GetAllMP() lists them.
 *
 * @return array [ PERIOD_ID => COURSE_PERIOD_ID ]
 */
function _teacherMcpOfficeSections( $student_id, $date, $period_ids, $all_mp )
{
	global $DatabaseType;

	$periods_list = implode( ',', array_map( 'intval', $period_ids ) );

	if ( SchoolInfo( 'NUMBER_DAYS_ROTATION' ) !== null )
	{
		$rotation = (int) SchoolInfo( 'NUMBER_DAYS_ROTATION' );

		$day = "position(substring('MTWHFSU' FROM cast(
			(SELECT CASE COUNT(SCHOOL_DATE)%" . $rotation . " WHEN 0 THEN " . $rotation . " ELSE COUNT(SCHOOL_DATE)%" . $rotation . " END AS day_number
			FROM attendance_calendar
			WHERE SCHOOL_ID=ac.SCHOOL_ID
			AND CALENDAR_ID=cp.CALENDAR_ID
			AND SCHOOL_DATE<=ac.SCHOOL_DATE
			AND SCHOOL_DATE>=(SELECT START_DATE
				FROM school_marking_periods
				WHERE ac.SCHOOL_DATE BETWEEN START_DATE AND END_DATE
				AND MP='QTR'
				AND SCHOOL_ID=ac.SCHOOL_ID
				AND SYEAR=ac.SYEAR)) " .
			( $DatabaseType === 'mysql' ? "AS UNSIGNED)" : "AS INT)" ) . " FOR 1) IN cpsp.DAYS)>0";
	}
	else
	{
		$day = "position(substring('UMTWHFS' FROM " .
			( $DatabaseType === 'mysql' ?
				"DAYOFWEEK(ac.SCHOOL_DATE)" :
				"cast(extract(DOW FROM ac.SCHOOL_DATE)+1 AS int)" ) .
			" FOR 1) IN cpsp.DAYS)>0";
	}

	$rows = DBGet( "SELECT s.COURSE_PERIOD_ID,cpsp.PERIOD_ID
		FROM schedule s,course_periods cp,attendance_calendar ac,school_periods sp,course_period_school_periods cpsp
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		AND cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND cp.COURSE_PERIOD_ID=cpsp.COURSE_PERIOD_ID
		AND ac.SCHOOL_DATE='" . $date . "'
		AND ac.CALENDAR_ID=cp.CALENDAR_ID
		AND sp.PERIOD_ID=cpsp.PERIOD_ID
		AND cpsp.PERIOD_ID IN (" . $periods_list . ")
		AND position(',0,' IN cp.DOES_ATTENDANCE)>0
		AND (ac.SCHOOL_DATE BETWEEN s.START_DATE AND s.END_DATE OR (s.END_DATE IS NULL AND ac.SCHOOL_DATE>=s.START_DATE))
		AND ((sp.BLOCK IS NULL AND " . $day . ") OR (sp.BLOCK IS NOT NULL AND ac.BLOCK=sp.BLOCK))
		AND s.MARKING_PERIOD_ID IN (" . $all_mp . ")
		AND ac.SCHOOL_ID=s.SCHOOL_ID
		AND ac.SYEAR=s.SYEAR" );

	$sections = [];

	foreach ( (array) $rows as $row )
	{
		if ( ! isset( $sections[ (int) $row['PERIOD_ID'] ] ) )
		{
			$sections[ (int) $row['PERIOD_ID'] ] = (int) $row['COURSE_PERIOD_ID'];
		}
	}

	// In the school's period order.
	return array_replace( array_intersect_key( _teacherMcpOfficePeriods(), $sections ), $sections );
}

/**
 * get_office_attendance_options
 *
 * @return array
 */
function TeacherMcpToolOfficeAttendanceOptions()
{
	$codes = [];

	foreach ( _teacherMcpOfficeCodes() as $rows )
	{
		$code = $rows[1];

		$codes[] = [
			'code_id' => (int) $code['ID'],
			'short_name' => $code['SHORT_NAME'],
			'title' => $code['TITLE'],
			'state' => $code['STATE_CODE'],
			'teacher_code' => $code['TYPE'] === 'teacher',
			'default' => $code['DEFAULT_CODE'] === 'Y',
		];
	}

	$periods = [];

	foreach ( _teacherMcpOfficePeriods() as $period_id => $period )
	{
		$periods[] = [ 'period_id' => $period_id, 'short_name' => $period['SHORT_NAME'], 'title' => $period['TITLE'] ];
	}

	$year = DBGet( "SELECT MIN(SCHOOL_DATE) AS FIRST_DAY,MAX(SCHOOL_DATE) AS LAST_DAY
		FROM attendance_calendar
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND MINUTES!='0'" );

	return [
		'today' => DBDate(),
		'first_school_day' => issetVal( $year[1]['FIRST_DAY'] ),
		'last_school_day' => issetVal( $year[1]['LAST_DAY'] ),
		'codes' => $codes,
		'periods' => $periods,
	];
}

/**
 * find_attendance_students
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolFindAttendanceStudents( $args )
{
	$where = '';

	$name = trim( (string) issetVal( $args['name'], '' ) );

	if ( $name !== '' )
	{
		$where .= ctype_digit( $name ) ?
			" AND s.STUDENT_ID='" . (int) $name . "'" :
			" AND (LOWER(s.FIRST_NAME) LIKE '%" . DBEscapeString( mb_strtolower( $name ) ) . "%'
				OR LOWER(s.LAST_NAME) LIKE '%" . DBEscapeString( mb_strtolower( $name ) ) . "%'
				OR LOWER(s.FIRST_NAME||' '||s.LAST_NAME) LIKE '%" . DBEscapeString( mb_strtolower( $name ) ) . "%')";
	}

	$grade = trim( (string) issetVal( $args['grade_level'], '' ) );

	if ( $grade !== '' )
	{
		$where .= " AND (sg.SHORT_NAME='" . DBEscapeString( $grade ) . "' OR sg.TITLE='" . DBEscapeString( $grade ) . "')";
	}

	$rows = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,sg.SHORT_NAME AS GRADE
		FROM students s
		JOIN student_enrollment se ON se.STUDENT_ID=s.STUDENT_ID
		LEFT JOIN school_gradelevels sg ON sg.ID=se.GRADE_ID
		WHERE se.SYEAR='" . UserSyear() . "'
		AND se.SCHOOL_ID='" . UserSchool() . "'
		AND se.START_DATE<='" . DBDate() . "'
		AND (se.END_DATE IS NULL OR se.END_DATE>='" . DBDate() . "')" . $where . "
		ORDER BY s.LAST_NAME,s.FIRST_NAME
		LIMIT 1001" );

	$students = array_map( function( $s )
	{
		return [
			'student_id' => (int) $s['STUDENT_ID'],
			'name' => $s['LAST_NAME'] . ', ' . $s['FIRST_NAME'],
			'grade_level' => $s['GRADE'],
		];
	}, array_values( (array) $rows ) );

	return [
		'students' => array_slice( $students, 0, 1000 ),
		'more' => count( $students ) > 1000,
	];
}

/**
 * Attendance of students on days, by student and date
 *
 * @param int[]    $student_ids Student IDs.
 * @param string   $start       First date.
 * @param string   $end         Last date.
 * @param int[]    $period_ids  Only these periods (empty: all).
 *
 * @return array [ student_id => [ date => { daily, periods } ] ]
 */
function _teacherMcpOfficeAttendance( $student_ids, $start, $end, $period_ids = [] )
{
	$students_list = implode( ',', array_map( 'intval', $student_ids ) );

	$range = " AND SCHOOL_DATE BETWEEN '" . $start . "' AND '" . $end . "'";

	$attendance = [];

	foreach ( (array) DBGet( "SELECT STUDENT_ID,SCHOOL_DATE,STATE_VALUE,MINUTES_PRESENT,COMMENT
		FROM attendance_day
		WHERE STUDENT_ID IN (" . $students_list . ")" . $range ) as $day )
	{
		$attendance[ (int) $day['STUDENT_ID'] ][ $day['SCHOOL_DATE'] ]['daily'] = _teacherMcpOfficeDaily( $day );
	}

	$rows = DBGet( "SELECT ap.STUDENT_ID,ap.SCHOOL_DATE,ap.PERIOD_ID,ap.ATTENDANCE_CODE,ap.ATTENDANCE_TEACHER_CODE,
		ap.ADMIN,ap.ATTENDANCE_REASON,ap.COMMENT,ap.COURSE_PERIOD_ID,
		COALESCE(sp.SHORT_NAME,sp.TITLE) AS PERIOD,cp.TITLE AS SECTION
		FROM attendance_period ap
		LEFT JOIN school_periods sp ON sp.PERIOD_ID=ap.PERIOD_ID
		LEFT JOIN course_periods cp ON cp.COURSE_PERIOD_ID=ap.COURSE_PERIOD_ID
		WHERE ap.STUDENT_ID IN (" . $students_list . ")" .
		str_replace( 'SCHOOL_DATE', 'ap.SCHOOL_DATE', $range ) .
		( $period_ids ? " AND ap.PERIOD_ID IN (" . implode( ',', array_map( 'intval', $period_ids ) ) . ")" : '' ) . "
		ORDER BY ap.SCHOOL_DATE,sp.SORT_ORDER IS NULL,sp.SORT_ORDER,sp.TITLE" );

	foreach ( (array) $rows as $row )
	{
		$office = $row['ADMIN'] === 'Y';

		$attendance[ (int) $row['STUDENT_ID'] ][ $row['SCHOOL_DATE'] ]['periods'][] = [
			'period_id' => (int) $row['PERIOD_ID'],
			'period' => $row['PERIOD'],
			'section' => $row['SECTION'],
			'course_period_id' => $row['COURSE_PERIOD_ID'] ? (int) $row['COURSE_PERIOD_ID'] : null,
			'code' => _teacherMcpOfficeCode( $row['ATTENDANCE_CODE'] ),
			'entered_by' => $office ? 'office' : 'teacher',
			'teacher_code' => $office ? _teacherMcpOfficeCode( $row['ATTENDANCE_TEACHER_CODE'] ) : null,
			'reason' => (string) $row['ATTENDANCE_REASON'],
			'comment' => (string) $row['COMMENT'],
		];
	}

	return $attendance;
}

/**
 * get_student_attendance
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentAttendance( $args )
{
	$student = _teacherMcpOfficeStudent( TeacherMcpArgInt( $args, 'student_id', true ) );

	$start = TeacherMcpArgDate( $args, 'start_date' );

	$end = empty( $args['end_date'] ) ? $start : TeacherMcpArgDate( $args, 'end_date' );

	if ( $end < $start )
	{
		throw new TeacherMcpToolError( 'end_date is before start_date.' );
	}

	if ( ( strtotime( $end ) - strtotime( $start ) ) / 86400 > 61 )
	{
		throw new TeacherMcpToolError( 'At most 62 days at a time.' );
	}

	$school_days = array_column( (array) DBGet( "SELECT DISTINCT ac.SCHOOL_DATE
		FROM attendance_calendar ac
		WHERE ac.SYEAR='" . UserSyear() . "'
		AND ac.SCHOOL_ID='" . UserSchool() . "'
		AND ac.MINUTES!='0'
		AND ac.CALENDAR_ID=(SELECT se.CALENDAR_ID
			FROM student_enrollment se
			WHERE se.STUDENT_ID='" . (int) $student['STUDENT_ID'] . "'
			AND se.SYEAR=ac.SYEAR
			AND se.SCHOOL_ID=ac.SCHOOL_ID
			ORDER BY se.START_DATE DESC
			LIMIT 1)
		AND ac.SCHOOL_DATE BETWEEN '" . $start . "' AND '" . $end . "'
		ORDER BY ac.SCHOOL_DATE" ), 'SCHOOL_DATE' );

	$attendance = issetVal( _teacherMcpOfficeAttendance( [ (int) $student['STUDENT_ID'] ], $start, $end )[ (int) $student['STUDENT_ID'] ], [] );

	$days = [];

	foreach ( array_unique( array_merge( $school_days, array_keys( $attendance ) ) ) as $date )
	{
		$days[ $date ] = [
			'date' => $date,
			'school_day' => in_array( $date, $school_days ),
			'daily' => issetVal( $attendance[ $date ]['daily'] ),
			'periods' => issetVal( $attendance[ $date ]['periods'], [] ),
		];
	}

	ksort( $days );

	return [
		'student' => [
			'student_id' => (int) $student['STUDENT_ID'],
			'name' => $student['LAST_NAME'] . ', ' . $student['FIRST_NAME'],
			'grade_level' => $student['GRADE'],
		],
		'days' => array_values( $days ),
	];
}

/**
 * Student enrolled in the school this year
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function _teacherMcpOfficeStudent( $student_id )
{
	$student = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,
		(SELECT sg.SHORT_NAME FROM school_gradelevels sg WHERE sg.ID=se.GRADE_ID) AS GRADE
		FROM students s
		JOIN student_enrollment se ON se.STUDENT_ID=s.STUDENT_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND se.SYEAR='" . UserSyear() . "'
		AND se.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY se.START_DATE DESC
		LIMIT 1" );

	if ( ! $student )
	{
		throw new TeacherMcpToolError( 'Student ' . (int) $student_id . ' is not enrolled in this school this school year (see find_attendance_students).' );
	}

	return $student[1];
}

/**
 * add_office_absences
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolAddOfficeAbsences( $args )
{
	if ( empty( $args['student_ids'] ) || ! is_array( $args['student_ids'] ) )
	{
		throw new TeacherMcpToolError( 'student_ids must be a non-empty array.' );
	}

	$ids = array_values( array_unique( array_map( 'intval', $args['student_ids'] ) ) );

	if ( count( $ids ) > 1000 )
	{
		throw new TeacherMcpToolError( 'At most 1000 students at a time.' );
	}

	if ( empty( $args['dates'] ) || ! is_array( $args['dates'] ) )
	{
		throw new TeacherMcpToolError( 'dates must be a non-empty array.' );
	}

	$dates = array_values( array_unique( array_map( 'strval', $args['dates'] ) ) );

	if ( count( $dates ) > 31 )
	{
		throw new TeacherMcpToolError( 'At most 31 dates at a time.' );
	}

	foreach ( $dates as $date )
	{
		if ( ! NextApiIsDate( $date ) )
		{
			throw new TeacherMcpToolError( 'Dates must be YYYY-MM-DD: ' . $date );
		}
	}

	sort( $dates );

	$school_days = array_column( (array) DBGet( "SELECT DISTINCT SCHOOL_DATE
		FROM attendance_calendar
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND MINUTES!='0'
		AND SCHOOL_DATE IN ('" . implode( "','", $dates ) . "')" ), 'SCHOOL_DATE' );

	$not_school_days = array_values( array_diff( $dates, $school_days ) );

	if ( $not_school_days )
	{
		throw new TeacherMcpToolError( 'Not school days this school year: ' . implode( ', ', $not_school_days ) . '.' );
	}

	$code_id = TeacherMcpArgInt( $args, 'code_id', true );

	if ( empty( _teacherMcpOfficeCodes()[ $code_id ] ) )
	{
		throw new TeacherMcpToolError( 'Unknown code_id ' . $code_id . ' (see get_office_attendance_options).' );
	}

	$periods = _teacherMcpOfficePeriods();

	$period_ids = array_keys( $periods );

	if ( ! empty( $args['period_ids'] ) )
	{
		if ( ! is_array( $args['period_ids'] ) )
		{
			throw new TeacherMcpToolError( 'period_ids must be an array.' );
		}

		$period_ids = array_values( array_unique( array_map( 'intval', $args['period_ids'] ) ) );

		$unknown = array_diff( $period_ids, array_keys( $periods ) );

		if ( $unknown )
		{
			throw new TeacherMcpToolError( 'Periods that do not take attendance: ' . implode( ', ', $unknown ) . ' (see get_office_attendance_options).' );
		}
	}

	if ( ! $period_ids )
	{
		throw new TeacherMcpToolError( 'No period of the school takes attendance.' );
	}

	$reason = trim( strip_tags( (string) issetVal( $args['reason'], '' ) ) );

	if ( mb_strlen( $reason ) > 100 )
	{
		throw new TeacherMcpToolError( 'reason is longer than 100 characters.' );
	}

	// DBInsert(), DBUpdate() and UpdateAttendanceDaily() take escaped values, as $_REQUEST is.
	$reason_sql = DBEscapeString( $reason );

	// Students of the school this year (Add Absences' security fix #376).
	$enrolled = array_map( 'intval', array_column( (array) DBGet( "SELECT DISTINCT STUDENT_ID
		FROM student_enrollment
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STUDENT_ID IN (" . implode( ',', $ids ? $ids : [ 0 ] ) . ")" ), 'STUDENT_ID' ) );

	$student_ids = array_values( array_intersect( $ids, $enrolled ) );

	$not_enrolled = array_values( array_diff( $ids, $enrolled ) );

	$quarters = [];

	foreach ( $dates as $date )
	{
		$current_mp = GetCurrentMP( 'QTR', $date, false );

		$quarters[ $date ] = $current_mp ? [ (int) $current_mp, GetAllMP( 'QTR', $current_mp ) ] : null;
	}

	$existing = [];

	if ( $student_ids )
	{
		foreach ( (array) DBGet( "SELECT STUDENT_ID,SCHOOL_DATE,PERIOD_ID
			FROM attendance_period
			WHERE STUDENT_ID IN (" . implode( ',', $student_ids ) . ")
			AND SCHOOL_DATE IN ('" . implode( "','", $dates ) . "')
			AND PERIOD_ID IN (" . implode( ',', $period_ids ) . ")" ) as $row )
		{
			$existing[ $row['STUDENT_ID'] . '|' . $row['SCHOOL_DATE'] . '|' . $row['PERIOD_ID'] ] = true;
		}
	}

	$marked = [];

	$records = 0;

	db_trans_start();

	foreach ( $student_ids as $student_id )
	{
		foreach ( $dates as $date )
		{
			if ( ! $quarters[ $date ] )
			{
				continue;
			}

			list( $current_mp, $all_mp ) = $quarters[ $date ];

			$sections = _teacherMcpOfficeSections( $student_id, $date, $period_ids, $all_mp );

			foreach ( $sections as $period_id => $course_period_id )
			{
				if ( empty( $existing[ $student_id . '|' . $date . '|' . $period_id ] ) )
				{
					DBInsert(
						'attendance_period',
						[
							'STUDENT_ID' => (int) $student_id,
							'SCHOOL_DATE' => $date,
							'PERIOD_ID' => (int) $period_id,
							'MARKING_PERIOD_ID' => (int) $current_mp,
							'COURSE_PERIOD_ID' => (int) $course_period_id,
							'ATTENDANCE_CODE' => $code_id,
							'ATTENDANCE_REASON' => $reason_sql,
							'ADMIN' => 'Y',
						]
					);
				}
				else
				{
					DBUpdate(
						'attendance_period',
						[
							'ATTENDANCE_CODE' => $code_id,
							'ATTENDANCE_REASON' => $reason_sql,
							'ADMIN' => 'Y',
							'COURSE_PERIOD_ID' => (int) $course_period_id,
						],
						[
							'STUDENT_ID' => (int) $student_id,
							'SCHOOL_DATE' => $date,
							'PERIOD_ID' => (int) $period_id,
						]
					);
				}

				$marked[ $student_id ][ $date ][] = $periods[ $period_id ]['SHORT_NAME'];

				$records++;
			}

			UpdateAttendanceDaily( $student_id, $date, ( $reason !== '' ? $reason_sql : false ) );
		}
	}

	db_trans_commit();

	$daily = $student_ids ? _teacherMcpOfficeAttendance( $student_ids, $dates[0], end( $dates ), [ -1 ] ) : [];

	$students = [];

	$no_class = [];

	foreach ( $student_ids as $student_id )
	{
		if ( empty( $marked[ $student_id ] ) )
		{
			$no_class[] = $student_id;

			continue;
		}

		$days = [];

		foreach ( $marked[ $student_id ] as $date => $period_names )
		{
			$days[] = [
				'date' => $date,
				'periods' => $period_names,
				'daily' => issetVal( $daily[ $student_id ][ $date ]['daily'] ),
			];
		}

		$students[] = [ 'student_id' => $student_id, 'days' => $days ];
	}

	$code = _teacherMcpOfficeCode( $code_id );

	return [
		'code' => $code,
		'reason' => $reason,
		'records' => $records,
		'students' => count( $students ) > 100 ? count( $students ) : $students,
		'students_with_no_class_to_mark' => $no_class,
		'not_enrolled' => $not_enrolled,
		'dates_outside_quarters' => array_keys( array_filter( $quarters, function( $q ) { return ! $q; } ) ),
	];
}
