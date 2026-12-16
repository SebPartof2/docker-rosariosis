<?php
/**
 * Quick Swap (admin): move a student from one section to another section that
 * meets the same period, on a switch date.
 *
 * The old section is dropped the day before the switch date (its attendance from
 * the switch date on is removed, as Scheduling > Schedule does), the new one starts
 * on the switch date, and the student's course request for the old course is
 * replaced by one for the new course.
 *
 * Follows Scheduling > Schedule permissions: use to look, edit to swap.
 * Requires Student.fnc.php, AdminStudents.fnc.php and Section.fnc.php.
 *
 * @package Next plugin
 */

/**
 * Admins with access to Scheduling > Schedule (and Students > Student Info) only
 *
 * @param bool $edit Swapping: needs edit permission.
 */
function _nextQuickSwapAllowed( $edit = false )
{
	if ( ! AllowUse( 'Scheduling/Schedule.php' )
		|| ( $edit && ! AllowEdit( 'Scheduling/Schedule.php' ) ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}
}

/**
 * The student and their classes running today or later, by period
 *
 * @param int $student_id Student ID.
 *
 * @return array { student, today, canEdit, periods: [ { periodId, title, shortName } ], classes }
 */
function NextQuickSwapStudent( $student_id )
{
	_nextQuickSwapAllowed();

	$student = _nextAdminStudentRow( $student_id );

	$periods_RET = DBGet( "SELECT PERIOD_ID,TITLE,SHORT_NAME
		FROM school_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	$today = DBDate();

	$classes_RET = DBGet( "SELECT s.COURSE_PERIOD_ID,s.START_DATE,s.END_DATE
		FROM schedule s
		JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=s.MARKING_PERIOD_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . $today . "')
		AND mp.END_DATE>='" . $today . "'
		ORDER BY s.START_DATE" );

	$sections = _nextQuickSwapSections( array_column( (array) $classes_RET, 'COURSE_PERIOD_ID' ) );

	$classes = [];

	foreach ( (array) $classes_RET as $class )
	{
		$section = issetVal( $sections[ (int) $class['COURSE_PERIOD_ID'] ] );

		if ( ! $section )
		{
			continue;
		}

		$classes[] = $section + [
			'start' => $class['START_DATE'],
			'end' => $class['END_DATE'],
		];
	}

	return [
		'student' => [
			'studentId' => (int) $student['STUDENT_ID'],
			'name' => trim( $student['FIRST_NAME'] . ' ' . $student['LAST_NAME'] ),
			'lastFirst' => $student['LAST_NAME'] . ', ' . $student['FIRST_NAME'],
			'grade' => $student['GRADE_SHORT'],
			'active' => $student['START_DATE'] <= $today && ( ! $student['END_DATE'] || $student['END_DATE'] >= $today ),
			'photo' => _nextStudentPhoto( $student['STUDENT_ID'] ),
		],
		'today' => $today,
		'canEdit' => AllowEdit( 'Scheduling/Schedule.php' ),
		'periods' => array_values( array_map( function( $period )
		{
			return [
				'periodId' => (int) $period['PERIOD_ID'],
				'title' => $period['TITLE'],
				'shortName' => $period['SHORT_NAME'] ?: $period['TITLE'],
			];
		}, (array) $periods_RET ) ),
		'classes' => $classes,
	];
}

/**
 * Sections of the school year, with course, teacher, term and meetings
 *
 * @param array $cp_ids Course period IDs.
 *
 * @return array [ course period ID => section ]
 */
function _nextQuickSwapSections( $cp_ids )
{
	$cp_ids = array_unique( array_filter( array_map( 'intval', (array) $cp_ids ) ) );

	if ( ! $cp_ids )
	{
		return [];
	}

	$list = implode( ',', $cp_ids );

	$sections_RET = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.COURSE_ID,cp.SHORT_NAME,cp.ROOM,cp.TOTAL_SEATS,
		cp.MARKING_PERIOD_ID,cp.MP,cp.CALENDAR_ID,cp.TEACHER_ID,
		c.TITLE AS COURSE_TITLE,c.SUBJECT_ID,cs.TITLE AS SUBJECT_TITLE,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST,
		mp.TITLE AS MP_TITLE,mp.SHORT_NAME AS MP_SHORT,mp.START_DATE AS MP_START,mp.END_DATE AS MP_END
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		LEFT JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
		WHERE cp.COURSE_PERIOD_ID IN (" . $list . ")
		AND cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'" );

	$meetings_RET = DBGet( "SELECT cpsp.COURSE_PERIOD_ID,cpsp.PERIOD_ID,cpsp.DAYS,sp.TITLE,sp.SHORT_NAME
		FROM course_period_school_periods cpsp
		JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
		WHERE cpsp.COURSE_PERIOD_ID IN (" . $list . ")
		ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER,sp.TITLE" );

	$meetings = [];

	foreach ( (array) $meetings_RET as $meeting )
	{
		$meetings[ (int) $meeting['COURSE_PERIOD_ID'] ][] = [
			'periodId' => (int) $meeting['PERIOD_ID'],
			'period' => $meeting['SHORT_NAME'] ?: $meeting['TITLE'],
			'days' => (string) $meeting['DAYS'],
		];
	}

	$sections = [];

	foreach ( (array) $sections_RET as $row )
	{
		$id = (int) $row['COURSE_PERIOD_ID'];

		$sections[ $id ] = [
			'coursePeriodId' => $id,
			'courseId' => (int) $row['COURSE_ID'],
			'courseTitle' => ParseMLField( $row['COURSE_TITLE'] ),
			'subject' => ParseMLField( (string) $row['SUBJECT_TITLE'] ),
			'sectionCode' => $row['SHORT_NAME'],
			'room' => $row['ROOM'],
			'teacher' => trim( $row['TEACHER_FIRST'] . ' ' . $row['TEACHER_LAST'] ),
			'meetings' => issetVal( $meetings[ $id ], [] ),
			'term' => [
				'id' => (int) $row['MARKING_PERIOD_ID'],
				'title' => $row['MP_TITLE'],
				'shortName' => $row['MP_SHORT'] ?: $row['MP_TITLE'],
				'startDate' => $row['MP_START'],
				'endDate' => $row['MP_END'],
			],
			// For the swap and seat counts; dropped before answering.
			'_row' => $row,
		];
	}

	return $sections;
}

/**
 * Remove the internal fields of a section before sending it
 *
 * @param array $section Section.
 *
 * @return array
 */
function _nextQuickSwapPublic( $section )
{
	unset( $section['_row'] );

	return $section;
}

/**
 * The student's schedule entries of the section that run on or after the date
 *
 * @param int    $student_id Student ID.
 * @param int    $cp_id      Course period ID.
 * @param string $date       Switch date.
 *
 * @return array Schedule rows.
 */
function _nextQuickSwapEntries( $student_id, $cp_id, $date )
{
	return (array) DBGet( "SELECT START_DATE,END_DATE,COURSE_ID
		FROM schedule
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND COURSE_PERIOD_ID='" . (int) $cp_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND (END_DATE IS NULL OR END_DATE>='" . $date . "')" );
}

/**
 * Check a swap's student, class, period and date; 4xx when it cannot be done
 *
 * @param int    $student_id Student ID.
 * @param int    $cp_id      The student's class (course period ID).
 * @param int    $period_id  The period of that class to swap.
 * @param string $date       Switch date.
 *
 * @return array { student row, from: section, entries: schedule rows }
 */
function _nextQuickSwapCheck( $student_id, $cp_id, $period_id, $date )
{
	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	$student = _nextAdminStudentRow( $student_id );

	$from = issetVal( _nextQuickSwapSections( [ $cp_id ] )[ (int) $cp_id ] );

	if ( ! $from )
	{
		NextApiSend( 404, [ 'error' => 'section_not_found' ] );
	}

	if ( ! in_array( (int) $period_id, array_column( $from['meetings'], 'periodId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_period' ] );
	}

	$entries = _nextQuickSwapEntries( $student_id, $cp_id, $date );

	if ( ! $entries )
	{
		// Not in the class, or dropped before the switch date.
		NextApiSend( 409, [ 'error' => 'not_in_class' ] );
	}

	if ( $from['term']['endDate'] && $date > $from['term']['endDate'] )
	{
		NextApiSend( 409, [ 'error' => 'class_over' ] );
	}

	$year = DBGet( "SELECT MIN(START_DATE) AS START_DATE,MAX(END_DATE) AS END_DATE
		FROM school_marking_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" );

	if ( ! empty( $year[1]['START_DATE'] )
		&& ( $date < $year[1]['START_DATE'] || $date > $year[1]['END_DATE'] ) )
	{
		NextApiSend( 409, [ 'error' => 'outside_year' ] );
	}

	return [ 'student' => $student, 'from' => $from, 'entries' => $entries ];
}

/**
 * Sections the class can be swapped to: those that meet the period with a term
 * running on the switch date, with seats and schedule conflicts
 *
 * @param int    $student_id Student ID.
 * @param int    $cp_id      The student's class (course period ID).
 * @param int    $period_id  The period of that class to swap.
 * @param string $date       Switch date.
 *
 * @return array { from, dropDate, removesOld, enrolled, options: [ section + seats, full, sameCourse, sameSubject, conflicts, scheduled, inCourse ] }
 */
function NextQuickSwapOptions( $student_id, $cp_id, $period_id, $date )
{
	_nextQuickSwapAllowed();

	$check = _nextQuickSwapCheck( $student_id, $cp_id, $period_id, $date );

	$from = $check['from'];

	$options_RET = DBGet( "SELECT DISTINCT cp.COURSE_PERIOD_ID
		FROM course_periods cp
		JOIN course_period_school_periods cpsp ON cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND cpsp.PERIOD_ID='" . (int) $period_id . "'
		AND cp.COURSE_PERIOD_ID<>'" . (int) $cp_id . "'
		AND mp.START_DATE<='" . $date . "'
		AND mp.END_DATE>='" . $date . "'" );

	$options = _nextQuickSwapSections( array_column( (array) $options_RET, 'COURSE_PERIOD_ID' ) );

	// The student's other classes on or after the switch date, for conflicts.
	$others_RET = DBGet( "SELECT COURSE_PERIOD_ID,START_DATE,END_DATE
		FROM schedule
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND COURSE_PERIOD_ID<>'" . (int) $cp_id . "'
		AND (END_DATE IS NULL OR END_DATE>='" . $date . "')" );

	$others = _nextQuickSwapSections( array_column( (array) $others_RET, 'COURSE_PERIOD_ID' ) );

	$scheduled = array_map( 'intval', array_column( (array) $others_RET, 'COURSE_PERIOD_ID' ) );

	$other_courses = array_column( $others, 'courseId' );

	require_once 'modules/Scheduling/includes/calcSeats0.fnc.php';

	$default_calendar = (int) DBGetOne( "SELECT CALENDAR_ID
		FROM attendance_calendars
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY DEFAULT_CALENDAR IS NULL,DEFAULT_CALENDAR DESC,CALENDAR_ID
		LIMIT 1" );

	$list = [];

	foreach ( $options as $id => $option )
	{
		$row = $option['_row'];

		$total = $row['TOTAL_SEATS'] !== null && $row['TOTAL_SEATS'] !== '' ? (int) $row['TOTAL_SEATS'] : null;

		$filled = $total !== null ? (int) calcSeats0( [
			'COURSE_PERIOD_ID' => $id,
			'MARKING_PERIOD_ID' => $row['MARKING_PERIOD_ID'],
			'CALENDAR_ID' => $row['CALENDAR_ID'] ?: $default_calendar,
		], $date ) : null;

		$conflicts = [];

		foreach ( $others as $other_id => $other )
		{
			if ( $other_id !== $id && _nextQuickSwapOverlap( $option, $other ) )
			{
				$conflicts[] = $other['courseTitle'] . ' (' . implode( ', ', array_column( $other['meetings'], 'period' ) ) . ')';
			}
		}

		$list[] = _nextQuickSwapPublic( $option ) + [
			'seats' => $total !== null ? [ 'filled' => $filled, 'total' => $total ] : null,
			'full' => $total !== null && $filled >= $total,
			'sameCourse' => $option['courseId'] === $from['courseId'],
			'sameSubject' => (int) $row['SUBJECT_ID'] === (int) $from['_row']['SUBJECT_ID'],
			'conflicts' => array_values( array_unique( $conflicts ) ),
			'scheduled' => in_array( $id, $scheduled, true ),
			// Already taking the course in another section.
			'inCourse' => ! in_array( $id, $scheduled, true ) && in_array( $option['courseId'], $other_courses, true ),
		];
	}

	usort( $list, function( $a, $b )
	{
		// Same course, then the same subject, then the rest.
		return [ ! $a['sameCourse'], ! $a['sameSubject'], mb_strtolower( $a['courseTitle'] ), $a['sectionCode'], $a['teacher'] ]
			<=> [ ! $b['sameCourse'], ! $b['sameSubject'], mb_strtolower( $b['courseTitle'] ), $b['sectionCode'], $b['teacher'] ];
	} );

	$enrolled = (bool) DBGetOne( "SELECT 1
		FROM student_enrollment
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND START_DATE<='" . $date . "'
		AND (END_DATE IS NULL OR END_DATE>='" . $date . "')" );

	return [
		'from' => _nextQuickSwapPublic( $from ),
		'date' => $date,
		'dropDate' => date( 'Y-m-d', strtotime( $date . ' -1 day' ) ),
		// Started on or after the switch date: the old class is removed, not dropped.
		'removesOld' => min( array_column( $check['entries'], 'START_DATE' ) ) >= $date,
		'enrolled' => $enrolled,
		'options' => $list,
	];
}

/**
 * Do two sections meet at the same time: a shared period on a shared day, with terms that overlap
 *
 * @param array $a Section.
 * @param array $b Section.
 *
 * @return bool
 */
function _nextQuickSwapOverlap( $a, $b )
{
	if ( $a['term']['startDate'] > $b['term']['endDate']
		|| $b['term']['startDate'] > $a['term']['endDate'] )
	{
		return false;
	}

	foreach ( $a['meetings'] as $ma )
	{
		foreach ( $b['meetings'] as $mb )
		{
			if ( $ma['periodId'] === $mb['periodId']
				&& array_intersect( str_split( $ma['days'] ), str_split( $mb['days'] ) ) )
			{
				return true;
			}
		}
	}

	return false;
}

/**
 * Swap: drop the old section the day before the switch date, enroll in the new one
 * on the switch date, and replace the old course's request with the new course's
 *
 * @param array $body { studentId, fromCoursePeriodId, toCoursePeriodId, periodId, date }.
 *
 * @return array { ok, dropDate, removedOld, requestRemoved, requestAdded }
 */
function NextQuickSwap( $body )
{
	_nextQuickSwapAllowed( true );

	$swap = _nextQuickSwapPlan( $body );

	// One query: PostgreSQL runs it as one transaction, all or nothing.
	DBQuery( $swap['sql'] );

	return $swap['result'];
}

/**
 * Check a swap and build its SQL, without running it (Quick Swap, Section Board)
 *
 * @param array $body { studentId, fromCoursePeriodId, toCoursePeriodId, periodId, date }.
 *
 * @return array { sql, result: { ok, dropDate, removedOld, requestRemoved, requestAdded } }
 */
function _nextQuickSwapPlan( $body )
{
	$student_id = (int) issetVal( $body['studentId'] );
	$from_id = (int) issetVal( $body['fromCoursePeriodId'] );
	$to_id = (int) issetVal( $body['toCoursePeriodId'] );
	$period_id = (int) issetVal( $body['periodId'] );
	$date = (string) issetVal( $body['date'], '' );

	$check = _nextQuickSwapCheck( $student_id, $from_id, $period_id, $date );

	$from = $check['from'];

	$to = issetVal( _nextQuickSwapSections( [ $to_id ] )[ $to_id ] );

	if ( ! $to || $to_id === $from_id )
	{
		NextApiSend( 404, [ 'error' => 'section_not_found' ] );
	}

	if ( ! in_array( $period_id, array_column( $to['meetings'], 'periodId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_period' ] );
	}

	if ( $to['term']['startDate'] > $date || $to['term']['endDate'] < $date )
	{
		NextApiSend( 409, [ 'error' => 'term_not_running' ] );
	}

	if ( _nextQuickSwapEntries( $student_id, $to_id, $date ) )
	{
		NextApiSend( 409, [ 'error' => 'already_scheduled' ] );
	}

	$drop_date = date( 'Y-m-d', strtotime( $date . ' -1 day' ) );

	$where_student = "STUDENT_ID='" . $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'";

	$sql = '';

	$removed_old = false;

	foreach ( $check['entries'] as $entry )
	{
		$where_entry = $where_student . "
			AND COURSE_PERIOD_ID='" . $from_id . "'
			AND START_DATE='" . $entry['START_DATE'] . "'";

		if ( $entry['START_DATE'] >= $date )
		{
			// Starts on or after the switch date: never attended, remove it.
			$sql .= "DELETE FROM schedule WHERE " . $where_entry . ";";

			$removed_old = true;
		}
		else
		{
			$sql .= "UPDATE schedule SET END_DATE='" . $drop_date . "' WHERE " . $where_entry . ";";
		}
	}

	// As Scheduling > Schedule does on a drop: no attendance after the end date.
	$sql .= "DELETE FROM attendance_period
		WHERE STUDENT_ID='" . $student_id . "'
		AND COURSE_PERIOD_ID='" . $from_id . "'
		AND SCHOOL_DATE>='" . $date . "';";

	$row = $to['_row'];

	// Back to a section left the day before the switch date (a swap undone): reopen it.
	$reopen = DBGetOne( "SELECT START_DATE FROM schedule
		WHERE " . $where_student . "
		AND COURSE_PERIOD_ID='" . $to_id . "'
		AND END_DATE='" . $drop_date . "'
		ORDER BY START_DATE DESC
		LIMIT 1" );

	if ( $reopen )
	{
		$sql .= "UPDATE schedule SET END_DATE=NULL
			WHERE " . $where_student . "
			AND COURSE_PERIOD_ID='" . $to_id . "'
			AND START_DATE='" . $reopen . "';";
	}
	else
	{
		$sql .= "INSERT INTO schedule (SYEAR,SCHOOL_ID,STUDENT_ID,COURSE_ID,COURSE_PERIOD_ID,MP,MARKING_PERIOD_ID,START_DATE)
			VALUES ('" . UserSyear() . "','" . UserSchool() . "','" . $student_id . "','" .
				(int) $row['COURSE_ID'] . "','" . $to_id . "','" . DBEscapeString( (string) $row['MP'] ) . "','" .
				(int) $row['MARKING_PERIOD_ID'] . "','" . $date . "');";
	}

	$old_course = (int) $from['courseId'];
	$new_course = (int) $to['courseId'];

	$request_removed = false;

	if ( $old_course !== $new_course )
	{
		$request_removed = (bool) DBGetOne( "SELECT 1 FROM schedule_requests
			WHERE " . $where_student . " AND COURSE_ID='" . $old_course . "'" );

		$sql .= "DELETE FROM schedule_requests
			WHERE " . $where_student . "
			AND COURSE_ID='" . $old_course . "';";
	}

	$request_added = ! DBGetOne( "SELECT 1 FROM schedule_requests
		WHERE " . $where_student . " AND COURSE_ID='" . $new_course . "'" );

	if ( $request_added )
	{
		$sql .= "INSERT INTO schedule_requests (SYEAR,SCHOOL_ID,STUDENT_ID,SUBJECT_ID,COURSE_ID)
			VALUES ('" . UserSyear() . "','" . UserSchool() . "','" . $student_id . "','" .
				(int) $row['SUBJECT_ID'] . "','" . $new_course . "');";
	}

	return [
		'sql' => $sql,
		'result' => [
			'ok' => true,
			'dropDate' => $drop_date,
			'removedOld' => $removed_old,
			'requestRemoved' => $request_removed,
			'requestAdded' => $request_added,
		],
	];
}
