<?php
/**
 * Teaching Center: the teacher's sections for one date
 *
 * Mirrors RosarioSIS's own rules (modules/misc/Portal.php, TakeAttendance.php):
 * - a section meets on a date when the date is a school day of its calendar,
 *   its marking period covers the date, and its period's days (or rotation
 *   day, or block) match;
 * - attendance is taken when attendance_completed has the main teacher,
 *   date and period (secondary teachers take it as the main teacher);
 * - a section has a gradebook when it has a grading scale.
 *
 * @package Next plugin
 */

/**
 * Teaching Center payload
 *
 * @param string $date ISO date.
 *
 * @return array
 */
function NextTeachingCenter( $date )
{
	$staff_id = (int) User( 'STAFF_ID' );

	$qtr_id = GetCurrentMP( 'QTR', $date, false );

	// Quarter, its semester and full year: the marking periods a section can be scheduled in.
	$mp_ids = $qtr_id ? array_map( 'intval', explode( ',', str_replace( "'", '', GetAllMP( 'QTR', $qtr_id ) ) ) ) : [];

	$sections_RET = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.SHORT_NAME,cp.TITLE,cp.ROOM,cp.DOES_ATTENDANCE,
		cp.GRADE_SCALE_ID,cp.CALENDAR_ID,cp.TEACHER_ID,cp.MARKING_PERIOD_ID,
		c.COURSE_ID,c.TITLE AS COURSE_TITLE,c.SHORT_NAME AS COURSE_SHORT_NAME,cs.TITLE AS SUBJECT_TITLE,
		sp.PERIOD_ID,sp.TITLE AS PERIOD_TITLE,sp.SHORT_NAME AS PERIOD_SHORT_NAME,sp.SORT_ORDER,sp.BLOCK,cpsp.DAYS
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		JOIN course_period_school_periods cpsp ON cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND (cp.TEACHER_ID='" . $staff_id . "' OR cp.SECONDARY_TEACHER_ID='" . $staff_id . "')
		ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER,sp.TITLE,cp.SHORT_NAME" );

	$calendar_days = _nextCalendarDays( $date );

	$default_calendar_id = (int) DBGetOne( "SELECT CALENDAR_ID
		FROM attendance_calendars
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY DEFAULT_CALENDAR IS NULL,DEFAULT_CALENDAR DESC,CALENDAR_ID
		LIMIT 1" );

	$meeting = $not_meeting = [];

	foreach ( (array) $sections_RET as $section )
	{
		if ( ! in_array( (int) $section['MARKING_PERIOD_ID'], $mp_ids, true ) )
		{
			// Not scheduled this quarter (e.g. a semester 1 section in Q3).
			continue;
		}

		$calendar_day = issetVal( $calendar_days[ (int) $section['CALENDAR_ID'] ] );

		$item = [
			'coursePeriodId' => (int) $section['COURSE_PERIOD_ID'],
			'periodId' => (int) $section['PERIOD_ID'],
			'period' => $section['PERIOD_SHORT_NAME'] !== '' && $section['PERIOD_SHORT_NAME'] !== null ?
				ltrim( $section['PERIOD_SHORT_NAME'], '0' ) : $section['PERIOD_TITLE'],
			'periodTitle' => $section['PERIOD_TITLE'],
			'courseTitle' => ParseMLField( $section['COURSE_TITLE'] ),
			'sectionCode' => $section['SHORT_NAME'],
			'subject' => ParseMLField( $section['SUBJECT_TITLE'] ),
			'room' => $section['ROOM'],
		];

		if ( ! $calendar_day
			|| ! _nextSectionMeets( $section, $calendar_day, $qtr_id, $date ) )
		{
			$item['meetsOn'] = _nextMeetingDaysLabel( $section );

			$not_meeting[] = $item;

			continue;
		}

		$does_attendance = mb_strpos( (string) $section['DOES_ATTENDANCE'], ',0,' ) !== false;

		$item += [
			'students' => _nextStudentCount( $section['COURSE_PERIOD_ID'], $date, $mp_ids ),
			'attendance' => $does_attendance ?
				[ 'taken' => _nextAttendanceTaken( $section['TEACHER_ID'], $date, $section['PERIOD_ID'] ) ] :
				null,
			'gradebook' => $section['GRADE_SCALE_ID'] ?
				[ 'toScore' => _nextToScoreCount( $section, $date, $qtr_id ) ] :
				null,
		];

		$meeting[] = $item;
	}

	$day = issetVal( $calendar_days[ $default_calendar_id ] );

	return [
		'date' => $date,
		'today' => DBDate(),
		'schoolDay' => (bool) $day,
		'block' => $day ? $day['BLOCK'] : null,
		'rotationDay' => $day && SchoolInfo( 'NUMBER_DAYS_ROTATION' ) && $qtr_id ?
			_nextRotationDay( $default_calendar_id, $date, $qtr_id ) : null,
		'markingPeriodId' => $qtr_id ? (int) $qtr_id : null,
		'prevSchoolDay' => _nextSchoolDayNear( $default_calendar_id, $date, '<' ),
		'nextSchoolDay' => _nextSchoolDayNear( $default_calendar_id, $date, '>' ),
		'sections' => $meeting,
		'notMeeting' => $not_meeting,
	];
}

/**
 * Calendar rows for the date, by calendar ID
 *
 * @param string $date ISO date.
 *
 * @return array
 */
function _nextCalendarDays( $date )
{
	$days_RET = DBGet( "SELECT CALENDAR_ID,BLOCK,MINUTES
		FROM attendance_calendar
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND SCHOOL_DATE='" . $date . "'" );

	$days = [];

	foreach ( (array) $days_RET as $day )
	{
		$days[ (int) $day['CALENDAR_ID'] ] = $day;
	}

	return $days;
}

/**
 * Does the section meet on the date?
 *
 * @param array  $section      Section row.
 * @param array  $calendar_day Calendar row for the section's calendar.
 * @param int    $qtr_id       Quarter of the date.
 * @param string $date         ISO date.
 *
 * @return bool
 */
function _nextSectionMeets( $section, $calendar_day, $qtr_id, $date )
{
	if ( (string) $section['BLOCK'] !== '' )
	{
		return (string) $section['BLOCK'] === (string) $calendar_day['BLOCK'];
	}

	if ( SchoolInfo( 'NUMBER_DAYS_ROTATION' ) )
	{
		$day_number = _nextRotationDay( $section['CALENDAR_ID'], $date, $qtr_id );

		return mb_strpos( (string) $section['DAYS'], mb_substr( 'MTWHFSU', $day_number - 1, 1 ) ) !== false;
	}

	// date('w'): 0 = Sunday.
	$letter = mb_substr( 'UMTWHFS', (int) date( 'w', strtotime( $date ) ), 1 );

	return mb_strpos( (string) $section['DAYS'], $letter ) !== false;
}

/**
 * Rotation day number, counted from the start of the quarter (as RosarioSIS does)
 *
 * @param int    $calendar_id Calendar ID.
 * @param string $date        ISO date.
 * @param int    $qtr_id      Quarter ID.
 *
 * @return int 1 to NUMBER_DAYS_ROTATION.
 */
function _nextRotationDay( $calendar_id, $date, $qtr_id )
{
	$rotation = (int) SchoolInfo( 'NUMBER_DAYS_ROTATION' );

	$count = (int) DBGetOne( "SELECT COUNT(SCHOOL_DATE)
		FROM attendance_calendar
		WHERE SCHOOL_ID='" . UserSchool() . "'
		AND CALENDAR_ID='" . (int) $calendar_id . "'
		AND SCHOOL_DATE<='" . $date . "'
		AND SCHOOL_DATE>=(SELECT START_DATE
			FROM school_marking_periods
			WHERE MARKING_PERIOD_ID='" . (int) $qtr_id . "')" );

	return $count % $rotation === 0 ? $rotation : $count % $rotation;
}

/**
 * When a section meets, for "not meeting today"
 *
 * @param array $section Section row.
 *
 * @return string Block, rotation days or weekdays, as RosarioSIS stores them.
 */
function _nextMeetingDaysLabel( $section )
{
	if ( (string) $section['BLOCK'] !== '' )
	{
		return 'Day ' . $section['BLOCK'];
	}

	return (string) $section['DAYS'];
}

/**
 * Students scheduled in the section on the date
 *
 * @param int    $course_period_id Course period ID.
 * @param string $date             ISO date.
 * @param array  $mp_ids           Marking period IDs covering the date.
 *
 * @return int
 */
function _nextStudentCount( $course_period_id, $date, $mp_ids )
{
	return (int) DBGetOne( "SELECT COUNT(DISTINCT ss.STUDENT_ID)
		FROM schedule ss
		JOIN student_enrollment se ON se.STUDENT_ID=ss.STUDENT_ID
			AND se.SYEAR=ss.SYEAR
			AND se.SCHOOL_ID=ss.SCHOOL_ID
			AND se.START_DATE<='" . $date . "'
			AND (se.END_DATE IS NULL OR se.END_DATE>='" . $date . "')
		WHERE ss.COURSE_PERIOD_ID='" . (int) $course_period_id . "'
		AND ss.START_DATE<='" . $date . "'
		AND (ss.END_DATE IS NULL OR ss.END_DATE>='" . $date . "')
		AND ss.MARKING_PERIOD_ID IN (" . implode( ',', $mp_ids ) . ")" );
}

/**
 * Has the main teacher taken (period) attendance for the date?
 *
 * @param int    $teacher_id Main teacher staff ID.
 * @param string $date       ISO date.
 * @param int    $period_id  School period ID.
 *
 * @return bool
 */
function _nextAttendanceTaken( $teacher_id, $date, $period_id )
{
	return (bool) DBGetOne( "SELECT 1
		FROM attendance_completed
		WHERE STAFF_ID='" . (int) $teacher_id . "'
		AND SCHOOL_DATE='" . $date . "'
		AND PERIOD_ID='" . (int) $period_id . "'
		AND TABLE_NAME='0'" );
}

/**
 * Scores to enter: due assignments of the quarter x scheduled students with no grade
 * A blank grade is not counted in RosarioSIS averages, so these are what is left to score.
 *
 * @param array  $section Section row.
 * @param string $date    ISO date.
 * @param int    $qtr_id  Quarter ID.
 *
 * @return int
 */
function _nextToScoreCount( $section, $date, $qtr_id )
{
	if ( ! $qtr_id )
	{
		return 0;
	}

	return (int) DBGetOne( "SELECT COUNT(*)
		FROM gradebook_assignments ga
		JOIN schedule ss ON ss.COURSE_PERIOD_ID='" . (int) $section['COURSE_PERIOD_ID'] . "'
			AND ss.START_DATE<=COALESCE(ga.DUE_DATE,ga.ASSIGNED_DATE)
			AND (ss.END_DATE IS NULL OR ss.END_DATE>='" . $date . "')
		WHERE ga.STAFF_ID='" . (int) $section['TEACHER_ID'] . "'
		AND ga.MARKING_PERIOD_ID='" . (int) $qtr_id . "'
		AND (ga.COURSE_PERIOD_ID='" . (int) $section['COURSE_PERIOD_ID'] . "'
			OR (ga.COURSE_PERIOD_ID IS NULL AND ga.COURSE_ID='" . (int) $section['COURSE_ID'] . "'))
		AND COALESCE(ga.DUE_DATE,ga.ASSIGNED_DATE)<='" . $date . "'
		AND NOT EXISTS(SELECT 1
			FROM gradebook_grades gg
			WHERE gg.STUDENT_ID=ss.STUDENT_ID
			AND gg.ASSIGNMENT_ID=ga.ASSIGNMENT_ID
			AND gg.COURSE_PERIOD_ID=ss.COURSE_PERIOD_ID)" );
}

/**
 * Closest school day before or after the date, in the calendar
 *
 * @param int    $calendar_id Calendar ID.
 * @param string $date        ISO date.
 * @param string $direction   '<' (before) or '>' (after).
 *
 * @return string|null ISO date.
 */
function _nextSchoolDayNear( $calendar_id, $date, $direction )
{
	$direction = $direction === '<' ? '<' : '>';

	$day = DBGetOne( "SELECT SCHOOL_DATE
		FROM attendance_calendar
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND CALENDAR_ID='" . (int) $calendar_id . "'
		AND SCHOOL_DATE" . $direction . "'" . $date . "'
		ORDER BY SCHOOL_DATE " . ( $direction === '<' ? 'DESC' : 'ASC' ) . "
		LIMIT 1" );

	return $day ? $day : null;
}

/**
 * All the teacher's sections in the current marking period (for section pickers)
 *
 * @return array
 */
function NextSections()
{
	$staff_id = (int) User( 'STAFF_ID' );

	$mp_ids = UserMP() ? GetAllMP( 'QTR', UserMP() ) : '';

	// Wrapped: PostgreSQL does not allow output aliases inside ORDER BY expressions.
	$sections_RET = DBGet( "SELECT * FROM (SELECT cp.COURSE_PERIOD_ID,cp.SHORT_NAME,cp.ROOM,cp.DOES_ATTENDANCE,cp.GRADE_SCALE_ID,
		c.TITLE AS COURSE_TITLE,
		(SELECT sp.SHORT_NAME FROM course_period_school_periods cpsp
			JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER LIMIT 1) AS PERIOD_SHORT_NAME,
		(SELECT sp.SORT_ORDER FROM course_period_school_periods cpsp
			JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER LIMIT 1) AS PERIOD_SORT
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND (cp.TEACHER_ID='" . $staff_id . "' OR cp.SECONDARY_TEACHER_ID='" . $staff_id . "')" .
		( $mp_ids ? " AND cp.MARKING_PERIOD_ID IN (" . $mp_ids . ")" : '' ) . ") s
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,SHORT_NAME" );

	return array_values( array_map( function( $s )
	{
		return [
			'coursePeriodId' => (int) $s['COURSE_PERIOD_ID'],
			'period' => $s['PERIOD_SHORT_NAME'] !== null ? ltrim( $s['PERIOD_SHORT_NAME'], '0' ) : '',
			'courseTitle' => ParseMLField( $s['COURSE_TITLE'] ),
			'sectionCode' => $s['SHORT_NAME'],
			'room' => $s['ROOM'],
			'hasAttendance' => (string) $s['DOES_ATTENDANCE'] !== '',
			'hasGradebook' => (bool) $s['GRADE_SCALE_ID'],
		];
	}, (array) $sections_RET ) );
}
