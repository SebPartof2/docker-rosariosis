<?php
/**
 * Master schedule (admin): every section of the school by teacher and period
 *
 * Read-only. Uses the same tables as Scheduling > Courses: course_periods and
 * course_period_school_periods (one row per period a section meets, with its days).
 *
 * @package Next plugin
 */

/**
 * Admins with access to Scheduling > Courses only
 */
function NextMasterScheduleAllowed()
{
	if ( ! AllowUse( 'Scheduling/Courses.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}
}

/**
 * Master schedule for a term
 *
 * A section is in the term when its marking period overlaps the term's dates:
 * a full-year section shows in every quarter, an S1 section in S1, Q1 and Q2.
 * Seats are counted on the (sim) date, moved into the term and the section's
 * own marking period when it falls outside them.
 *
 * @param int $mp_id Term (FY, semester or quarter) ID. Defaults to the current quarter.
 *
 * @return array
 */
function NextMasterSchedule( $mp_id = 0 )
{
	NextMasterScheduleAllowed();

	$terms = _nextMasterTerms();

	if ( ! $terms )
	{
		NextApiSend( 409, [ 'error' => 'no_marking_periods' ] );
	}

	$term = null;

	foreach ( $terms as $one )
	{
		if ( $mp_id ? $one['id'] === (int) $mp_id : $one['current'] && $one['type'] === 'QTR' )
		{
			$term = $one;
		}
	}

	if ( ! $term && $mp_id )
	{
		NextApiSend( 400, [ 'error' => 'bad_marking_period' ] );
	}

	if ( ! $term )
	{
		// No current quarter (summer, sim date outside the year): the full year.
		$term = $terms[0];
	}

	$sections = _nextMasterSections( "AND mp.START_DATE<='" . $term['endDate'] . "'
		AND mp.END_DATE>='" . $term['startDate'] . "'" );

	_nextMasterSeats( $sections, $term );

	$teacher_ids = [];

	foreach ( $sections as $section )
	{
		$teacher_ids[ $section['teacherId'] ] = true;

		if ( $section['secondaryTeacherId'] )
		{
			$teacher_ids[ $section['secondaryTeacherId'] ] = true;
		}
	}

	return [
		'term' => $term,
		'terms' => $terms,
		'periods' => _nextMasterPeriods(),
		'subjects' => _nextMasterSubjects(),
		'teachers' => _nextMasterTeachers( array_keys( $teacher_ids ) ),
		'sections' => array_values( $sections ),
		'today' => DBDate(),
	];
}

/**
 * One section with its roster, for the side panel
 *
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Term the master schedule shows, to pick the roster date.
 *
 * @return array
 */
function NextMasterSection( $course_period_id, $mp_id = 0 )
{
	NextMasterScheduleAllowed();

	$sections = _nextMasterSections( "AND cp.COURSE_PERIOD_ID='" . (int) $course_period_id . "'" );

	if ( ! $sections )
	{
		NextApiSend( 404, [ 'error' => 'section_not_found' ] );
	}

	$term = null;

	foreach ( _nextMasterTerms() as $one )
	{
		if ( $one['id'] === (int) $mp_id )
		{
			$term = $one;
		}
	}

	$section = reset( $sections );

	if ( ! $term )
	{
		$term = [ 'startDate' => $section['term']['startDate'], 'endDate' => $section['term']['endDate'] ];
	}

	_nextMasterSeats( $sections, $term );

	$section = reset( $sections );

	$teachers = _nextMasterTeachers( array_filter( [ $section['teacherId'], $section['secondaryTeacherId'] ] ) );

	$students = [];

	if ( AllowUse( 'Students/Student.php' ) || AllowUse( 'Scheduling/Schedule.php' ) )
	{
		$students_RET = DBGet( "SELECT DISTINCT s.STUDENT_ID,s.FIRST_NAME,s.MIDDLE_NAME,s.LAST_NAME,s.NAME_SUFFIX,
			(SELECT SHORT_NAME FROM school_gradelevels WHERE ID=se.GRADE_ID) AS GRADE,
			ss.START_DATE
			FROM schedule ss
			JOIN students s ON s.STUDENT_ID=ss.STUDENT_ID
			JOIN student_enrollment se ON se.STUDENT_ID=ss.STUDENT_ID AND se.SYEAR=ss.SYEAR
			WHERE ss.COURSE_PERIOD_ID='" . (int) $section['coursePeriodId'] . "'
			AND ss.START_DATE<='" . $section['seatsDate'] . "'
			AND (ss.END_DATE IS NULL OR ss.END_DATE>='" . $section['seatsDate'] . "')
			AND se.START_DATE<='" . $section['seatsDate'] . "'
			AND (se.END_DATE IS NULL OR se.END_DATE>='" . $section['seatsDate'] . "')
			ORDER BY s.LAST_NAME,s.FIRST_NAME" );

		foreach ( (array) $students_RET as $student )
		{
			$students[] = [
				'studentId' => (int) $student['STUDENT_ID'],
				'firstName' => $student['FIRST_NAME'],
				'middleName' => (string) $student['MIDDLE_NAME'],
				'lastName' => $student['LAST_NAME'],
				'nameSuffix' => (string) $student['NAME_SUFFIX'],
				'grade' => $student['GRADE'],
				'startDate' => $student['START_DATE'],
			];
		}
	}

	return [
		'section' => $section,
		'teachers' => $teachers,
		'periods' => _nextMasterPeriods(),
		'students' => $students,
		'canSeeStudents' => AllowUse( 'Students/Student.php' ) || AllowUse( 'Scheduling/Schedule.php' ),
		'classicUrl' => 'Modules.php?modname=Scheduling/Courses.php&subject_id=' . $section['subjectId'] .
			'&course_id=' . $section['courseId'] . '&course_period_id=' . $section['coursePeriodId'],
	];
}

/**
 * Sections of the current school and year, keyed by course period ID
 *
 * @param string $where Extra SQL conditions (cp, c, mp aliases).
 *
 * @return array
 */
function _nextMasterSections( $where )
{
	$sections_RET = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.COURSE_ID,cp.SHORT_NAME,cp.TITLE,cp.ROOM,
		cp.TEACHER_ID,cp.SECONDARY_TEACHER_ID,cp.TOTAL_SEATS,cp.CREDITS,cp.DOES_ATTENDANCE,cp.GRADE_SCALE_ID,
		cp.GENDER_RESTRICTION,cp.CALENDAR_ID,cp.MARKING_PERIOD_ID,
		c.TITLE AS COURSE_TITLE,c.SHORT_NAME AS COURSE_SHORT_NAME,c.SUBJECT_ID,
		cs.TITLE AS SUBJECT_TITLE,
		mp.MP AS MP_TYPE,mp.TITLE AS MP_TITLE,mp.SHORT_NAME AS MP_SHORT_NAME,mp.START_DATE AS MP_START,mp.END_DATE AS MP_END
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "' " . $where . "
		ORDER BY c.TITLE,cp.SHORT_NAME" );

	if ( ! $sections_RET )
	{
		return [];
	}

	$sections = [];

	foreach ( $sections_RET as $row )
	{
		$sections[ (int) $row['COURSE_PERIOD_ID'] ] = [
			'coursePeriodId' => (int) $row['COURSE_PERIOD_ID'],
			'courseId' => (int) $row['COURSE_ID'],
			'courseTitle' => ParseMLField( $row['COURSE_TITLE'] ),
			'courseShortName' => $row['COURSE_SHORT_NAME'],
			'subjectId' => (int) $row['SUBJECT_ID'],
			'subject' => ParseMLField( (string) $row['SUBJECT_TITLE'] ),
			'sectionCode' => $row['SHORT_NAME'],
			'title' => $row['TITLE'],
			'room' => $row['ROOM'],
			'teacherId' => (int) $row['TEACHER_ID'],
			'secondaryTeacherId' => $row['SECONDARY_TEACHER_ID'] ? (int) $row['SECONDARY_TEACHER_ID'] : null,
			'totalSeats' => $row['TOTAL_SEATS'] !== null && $row['TOTAL_SEATS'] !== '' ? (int) $row['TOTAL_SEATS'] : null,
			'filledSeats' => 0,
			'seatsDate' => null,
			'credits' => $row['CREDITS'] !== null && $row['CREDITS'] !== '' ? (float) $row['CREDITS'] : null,
			'takesAttendance' => trim( (string) $row['DOES_ATTENDANCE'], ',' ) !== '',
			'hasGrades' => (bool) $row['GRADE_SCALE_ID'],
			'genderRestriction' => $row['GENDER_RESTRICTION'] && $row['GENDER_RESTRICTION'] !== 'N' ? $row['GENDER_RESTRICTION'] : null,
			'term' => [
				'id' => (int) $row['MARKING_PERIOD_ID'],
				'type' => $row['MP_TYPE'],
				'title' => $row['MP_TITLE'],
				'shortName' => $row['MP_SHORT_NAME'],
				'startDate' => $row['MP_START'],
				'endDate' => $row['MP_END'],
			],
			'meetings' => [],
		];
	}

	$meetings_RET = DBGet( "SELECT cpsp.COURSE_PERIOD_ID,cpsp.PERIOD_ID,cpsp.DAYS
		FROM course_period_school_periods cpsp
		WHERE cpsp.COURSE_PERIOD_ID IN (" . implode( ',', array_keys( $sections ) ) . ")
		ORDER BY cpsp.COURSE_PERIOD_SCHOOL_PERIODS_ID" );

	foreach ( (array) $meetings_RET as $meeting )
	{
		$sections[ (int) $meeting['COURSE_PERIOD_ID'] ]['meetings'][] = [
			'periodId' => (int) $meeting['PERIOD_ID'],
			'days' => (string) $meeting['DAYS'],
		];
	}

	return $sections;
}

/**
 * Students scheduled in each section on one date
 *
 * The date is today, moved inside both the term and the section's marking
 * period (first day of a term to come, last day of a term gone by), as
 * calcSeats0() does for one marking period.
 *
 * @param array $sections Sections, by reference: sets filledSeats and seatsDate.
 * @param array $term     Term with startDate and endDate.
 */
function _nextMasterSeats( &$sections, $term )
{
	if ( ! $sections )
	{
		return;
	}

	$today = DBDate();

	foreach ( $sections as &$section )
	{
		$start = max( $term['startDate'], $section['term']['startDate'] );
		$end = min( $term['endDate'], $section['term']['endDate'] );

		$section['seatsDate'] = min( max( $today, $start ), max( $start, $end ) );
	}

	unset( $section );

	$rows = DBGet( "SELECT ss.COURSE_PERIOD_ID,ss.STUDENT_ID,ss.START_DATE,ss.END_DATE,
		se.START_DATE AS ENROLLED,se.END_DATE AS DROPPED
		FROM schedule ss
		JOIN student_enrollment se ON se.STUDENT_ID=ss.STUDENT_ID AND se.SYEAR=ss.SYEAR
		WHERE ss.COURSE_PERIOD_ID IN (" . implode( ',', array_keys( $sections ) ) . ")" );

	$counted = [];

	foreach ( (array) $rows as $row )
	{
		$cp_id = (int) $row['COURSE_PERIOD_ID'];

		$date = $sections[ $cp_id ]['seatsDate'];

		if ( $row['START_DATE'] <= $date
			&& ( ! $row['END_DATE'] || $row['END_DATE'] >= $date )
			&& $row['ENROLLED'] && $row['ENROLLED'] <= $date
			&& ( ! $row['DROPPED'] || $row['DROPPED'] >= $date ) )
		{
			$counted[ $cp_id ][ (int) $row['STUDENT_ID'] ] = true;
		}
	}

	foreach ( $counted as $cp_id => $students )
	{
		$sections[ $cp_id ]['filledSeats'] = count( $students );
	}
}

/**
 * Terms of the school year: full year, semesters, quarters
 *
 * @return array Full year first, then each semester followed by its quarters.
 */
function _nextMasterTerms()
{
	$mps = DBGet( "SELECT MARKING_PERIOD_ID,MP,TITLE,SHORT_NAME,PARENT_ID,START_DATE,END_DATE,SORT_ORDER
		FROM school_marking_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND MP IN ('FY','SEM','QTR')
		ORDER BY START_DATE,SORT_ORDER" );

	$today = DBDate();

	$terms = [];

	foreach ( [ 'FY', 'SEM', 'QTR' ] as $type )
	{
		foreach ( (array) $mps as $mp )
		{
			if ( $mp['MP'] !== $type )
			{
				continue;
			}

			$terms[] = [
				'id' => (int) $mp['MARKING_PERIOD_ID'],
				'type' => $mp['MP'],
				'title' => $mp['TITLE'],
				'shortName' => $mp['SHORT_NAME'],
				'parentId' => $mp['PARENT_ID'] ? (int) $mp['PARENT_ID'] : null,
				'startDate' => $mp['START_DATE'],
				'endDate' => $mp['END_DATE'],
				'current' => $mp['START_DATE'] <= $today && $mp['END_DATE'] >= $today,
			];
		}
	}

	return $terms;
}

/**
 * School periods, in bell order
 *
 * @return array
 */
function _nextMasterPeriods()
{
	$periods = DBGet( "SELECT PERIOD_ID,TITLE,SHORT_NAME,SORT_ORDER,START_TIME,END_TIME
		FROM school_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	return array_map( function( $period )
	{
		return [
			'periodId' => (int) $period['PERIOD_ID'],
			'title' => ParseMLField( $period['TITLE'] ),
			'shortName' => $period['SHORT_NAME'],
			'startTime' => $period['START_TIME'],
			'endTime' => $period['END_TIME'],
		];
	}, array_values( (array) $periods ) );
}

/**
 * Course subjects
 *
 * @return array
 */
function _nextMasterSubjects()
{
	$subjects = DBGet( "SELECT SUBJECT_ID,TITLE
		FROM course_subjects
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	return array_map( function( $subject )
	{
		return [ 'subjectId' => (int) $subject['SUBJECT_ID'], 'title' => ParseMLField( $subject['TITLE'] ) ];
	}, array_values( (array) $subjects ) );
}

/**
 * Teachers by ID
 *
 * @param array $staff_ids Staff IDs.
 *
 * @return array
 */
function _nextMasterTeachers( $staff_ids )
{
	$staff_ids = array_map( 'intval', $staff_ids );

	if ( ! $staff_ids )
	{
		return [];
	}

	$staff = DBGet( "SELECT STAFF_ID,TITLE,FIRST_NAME,LAST_NAME,EMAIL
		FROM staff
		WHERE STAFF_ID IN (" . implode( ',', $staff_ids ) . ")
		ORDER BY LAST_NAME,FIRST_NAME" );

	return NextAddDepartments( array_map( function( $teacher )
	{
		return [
			'staffId' => (int) $teacher['STAFF_ID'],
			'title' => $teacher['TITLE'],
			'firstName' => $teacher['FIRST_NAME'],
			'lastName' => $teacher['LAST_NAME'],
			'email' => $teacher['EMAIL'],
		];
	}, array_values( (array) $staff ) ) );
}
