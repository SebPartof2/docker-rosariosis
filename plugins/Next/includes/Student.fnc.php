<?php
/**
 * Student card: what a teacher needs at a glance
 *
 * A teacher sees students scheduled in one of their sections this school year,
 * as RosarioSIS's student search does for teachers. Each part follows the
 * teacher's profile permissions on Students > Student Info tabs:
 * General Info (category 1) for the photo and enrollment, Addresses & Contacts
 * (category 3) for contacts.
 * Grades in all of the student's courses follow Grades > Student Grades.
 *
 * Requires Section.fnc.php.
 *
 * @package Next plugin
 */

require_once 'modules/Grades/includes/FinalGrades.inc.php';

/**
 * Student card payload
 *
 * @param int $student_id       Student ID.
 * @param int $course_period_id Section the card is opened from (0: none). Adds attendance and grade there.
 *
 * @return array
 */
function NextStudent( $student_id, $course_period_id = 0 )
{
	if ( ! AllowUse( 'Students/Student.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	if ( ! NextStudentsVisible( [ $student_id ] ) )
	{
		NextApiSend( 404, [ 'error' => 'student_not_found' ] );
	}

	if ( User( 'PROFILE' ) === 'admin' )
	{
		// The section part is for a teacher's own class.
		$course_period_id = 0;
	}

	$student = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,s.MIDDLE_NAME,s.NAME_SUFFIX,
		ssm.START_DATE,ssm.END_DATE,
		(SELECT TITLE FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_LEVEL,
		(SELECT SHORT_NAME FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_SHORT
		FROM students s
		LEFT JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
			AND ssm.SYEAR='" . UserSyear() . "'
			AND ssm.SCHOOL_ID='" . UserSchool() . "'
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		ORDER BY ssm.START_DATE DESC
		LIMIT 1" );

	$student = $student[1];

	$general = AllowUse( 'Students/Student.php&category_id=1' );

	$payload = [
		'studentId' => (int) $student['STUDENT_ID'],
		'name' => trim( $student['FIRST_NAME'] . ' ' . $student['MIDDLE_NAME'] . ' ' . $student['LAST_NAME'] . ' ' . $student['NAME_SUFFIX'] ),
		'firstName' => $student['FIRST_NAME'],
		'middleName' => (string) $student['MIDDLE_NAME'],
		'nameSuffix' => (string) $student['NAME_SUFFIX'],
		'lastName' => $student['LAST_NAME'],
		'gradeLevel' => $student['GRADE_LEVEL'],
		'grade' => $student['GRADE_SHORT'],
		'photo' => $general ? _nextStudentPhoto( $student_id ) : null,
		'enrolled' => $general ? [ 'start' => $student['START_DATE'], 'end' => $student['END_DATE'] ] : null,
		'schedule' => _nextStudentSchedule( $student_id, DBDate() ),
		'contacts' => AllowUse( 'Students/Student.php&category_id=3' ) ? _nextStudentContacts( $student_id ) : null,
		// Every graded course of the quarter, any teacher (Grades > Student Grades shows a teacher only theirs).
		'grades' => AllowUse( 'Grades/StudentGrades.php' ) ? _nextStudentGrades( $student_id ) : null,
		'section' => null,
		'classicUrl' => 'Modules.php?modname=Students/Student.php&student_id=' . (int) $student_id,
	];

	if ( $course_period_id )
	{
		$section = NextApiSection( $course_period_id );

		$in_section = DBGetOne( "SELECT 1
			FROM schedule
			WHERE STUDENT_ID='" . (int) $student_id . "'
			AND COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
			LIMIT 1" );

		if ( $in_section )
		{
			$payload['section'] = _nextStudentInSection( $section, $student_id );
		}
	}

	return $payload;
}

/**
 * Student photo URL, as Student Info finds it (any school year folder)
 *
 * @param int $student_id Student ID.
 *
 * @return string|null URL path.
 */
function _nextStudentPhoto( $student_id )
{
	global $StudentPicturesPath;

	$photos = glob( $StudentPicturesPath . '*/' . (int) $student_id . '.*jpg' ) ?: [];

	$photo = end( $photos );

	return $photo ? '/' . ltrim( $photo, './' ) : null;
}

/**
 * Student's classes on a date: period, course, teacher, room
 *
 * @param int    $student_id Student ID.
 * @param string $date       ISO date.
 *
 * @return array
 */
function _nextStudentSchedule( $student_id, $date )
{
	$qtr_id = GetCurrentMP( 'QTR', $date, false );

	$mp_sql = $qtr_id ? " AND s.MARKING_PERIOD_ID IN (" . GetAllMP( 'QTR', $qtr_id ) . ")" : '';

	$classes_RET = DBGet( "SELECT * FROM (SELECT DISTINCT cp.COURSE_PERIOD_ID,c.TITLE AS COURSE_TITLE,cs.TITLE AS SUBJECT_TITLE,cp.SHORT_NAME,cp.ROOM,
		(SELECT MIN(sp.SORT_ORDER) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT,
		(SELECT MIN(sp.SHORT_NAME) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST
		FROM schedule s
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND s.START_DATE<='" . $date . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . $date . "')" . $mp_sql . ") classes
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,COURSE_TITLE" );

	return array_map( function( $class )
	{
		return [
			'coursePeriodId' => (int) $class['COURSE_PERIOD_ID'],
			'period' => $class['PERIOD'],
			'courseTitle' => ParseMLField( $class['COURSE_TITLE'] ),
			'subject' => ParseMLField( (string) $class['SUBJECT_TITLE'] ),
			'sectionCode' => $class['SHORT_NAME'],
			'room' => $class['ROOM'],
			'teacher' => trim( $class['TEACHER_FIRST'] . ' ' . $class['TEACHER_LAST'] ),
		];
	}, array_values( (array) $classes_RET ) );
}

/**
 * Grades in each graded course of the quarter, whoever teaches it:
 * the current grade book total (FinalGradesQtrOrProCalculate(), with that
 * course's teacher's gradebook configuration) and the posted quarter grade.
 *
 * @param int $student_id Student ID.
 * @param int $mp_id      Quarter ID, 0 for the session quarter.
 *
 * @return array|null markingPeriod, courses. Null when there is no quarter.
 */
function _nextStudentGrades( $student_id, $mp_id = 0 )
{
	$mp_id = $mp_id ? (int) $mp_id : (int) UserMP();

	if ( ! $mp_id )
	{
		return null;
	}

	$start = GetMP( $mp_id, 'START_DATE' );
	$end = GetMP( $mp_id, 'END_DATE' );

	$courses_RET = DBGet( "SELECT * FROM (SELECT DISTINCT cp.COURSE_PERIOD_ID,cp.TEACHER_ID,c.TITLE AS COURSE_TITLE,
		cs.TITLE AS SUBJECT_TITLE,cp.SHORT_NAME,
		(SELECT MIN(sp.SORT_ORDER) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT,
		(SELECT MIN(sp.SHORT_NAME) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST,
		srcg.GRADE_LETTER AS POSTED_LETTER,srcg.GRADE_PERCENT AS POSTED_PERCENT
		FROM schedule s
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		LEFT JOIN student_report_card_grades srcg ON srcg.STUDENT_ID=s.STUDENT_ID
			AND srcg.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			AND srcg.MARKING_PERIOD_ID='" . $mp_id . "'
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND s.MARKING_PERIOD_ID IN (" . GetAllMP( 'QTR', $mp_id ) . ")
		AND s.START_DATE<='" . $end . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . $start . "')
		AND cp.GRADE_SCALE_ID IS NOT NULL) courses
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,COURSE_TITLE" );

	$staff_id = (int) User( 'STAFF_ID' );

	$courses = [];

	foreach ( (array) $courses_RET as $course )
	{
		$totals = NextAsTeacher( $course['TEACHER_ID'], $course['COURSE_PERIOD_ID'], function() use ( $course, $mp_id )
		{
			return FinalGradesQtrOrProCalculate( $course['COURSE_PERIOD_ID'], $mp_id );
		} );

		$total = issetVal( $totals[ $student_id ][1], [] );

		$courses[] = [
			'coursePeriodId' => (int) $course['COURSE_PERIOD_ID'],
			'period' => $course['PERIOD'],
			'courseTitle' => ParseMLField( $course['COURSE_TITLE'] ),
			'subject' => ParseMLField( (string) $course['SUBJECT_TITLE'] ),
			'sectionCode' => $course['SHORT_NAME'],
			'teacher' => trim( $course['TEACHER_FIRST'] . ' ' . $course['TEACHER_LAST'] ),
			'mine' => (int) $course['TEACHER_ID'] === $staff_id,
			'percent' => isset( $total['GRADE_PERCENT'] ) && $total['GRADE_PERCENT'] !== '' ? (float) $total['GRADE_PERCENT'] : null,
			'letter' => isset( $total['GRADE_LETTER'] ) && $total['GRADE_LETTER'] !== '' ? $total['GRADE_LETTER'] : null,
			'posted' => $course['POSTED_LETTER'] !== null || $course['POSTED_PERCENT'] !== null ? [
				'letter' => $course['POSTED_LETTER'],
				'percent' => $course['POSTED_PERCENT'] === null ? null : (float) $course['POSTED_PERCENT'],
			] : null,
		];
	}

	return [
		'markingPeriod' => [
			'id' => $mp_id,
			'title' => GetMP( $mp_id, 'TITLE' ),
			'shortName' => GetMP( $mp_id, 'SHORT_NAME' ),
		],
		'courses' => $courses,
	];
}

/**
 * Run grade calculations as a section's teacher
 *
 * FinalGradesQtrOrProCalculate() lists students with GetStuList(), which for a
 * teacher is limited to the session's course period (UserCoursePeriod()) and
 * its teacher. Run it as the course's teacher on that course period, as
 * FinalGradesGetAssignmentsPoints() does for admins, then restore the session.
 *
 * @param int      $teacher_id       Teacher (staff) ID.
 * @param int      $course_period_id Course period ID.
 * @param callable $callback         What to run.
 *
 * @return mixed What the callback returns.
 */
function NextAsTeacher( $teacher_id, $course_period_id, $callback )
{
	global $_ROSARIO;

	$user = $_ROSARIO['User'];

	$had_cp = array_key_exists( 'UserCoursePeriod', $_SESSION );

	$session_cp = $had_cp ? $_SESSION['UserCoursePeriod'] : null;

	UserImpersonateTeacher( (int) $teacher_id );

	$_SESSION['UserCoursePeriod'] = (string) (int) $course_period_id;

	try
	{
		return $callback();
	}
	finally
	{
		$_ROSARIO['User'] = $user;

		if ( $had_cp )
		{
			$_SESSION['UserCoursePeriod'] = $session_cp;
		}
		else
		{
			unset( $_SESSION['UserCoursePeriod'] );
		}
	}
}

/**
 * Contacts: name, relation, custody / emergency, phone and other contact info
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function _nextStudentContacts( $student_id )
{
	$people_RET = DBGet( "SELECT p.*,sjp.STUDENT_RELATION,sjp.CUSTODY,sjp.EMERGENCY,
		a.PHONE AS ADDRESS_PHONE
		FROM students_join_people sjp
		JOIN people p ON p.PERSON_ID=sjp.PERSON_ID
		LEFT JOIN address a ON a.ADDRESS_ID=sjp.ADDRESS_ID AND sjp.ADDRESS_ID<>'0'
		WHERE sjp.STUDENT_ID='" . (int) $student_id . "'
		ORDER BY sjp.CUSTODY IS NULL,sjp.EMERGENCY IS NULL,p.LAST_NAME,p.FIRST_NAME" );

	$contacts = [];

	foreach ( (array) $people_RET as $person )
	{
		$details = DBGet( "SELECT TITLE,VALUE
			FROM people_join_contacts
			WHERE PERSON_ID='" . (int) $person['PERSON_ID'] . "'
			ORDER BY ID" );

		$contacts[] = [
			'name' => trim( $person['FIRST_NAME'] . ' ' . $person['LAST_NAME'] ),
			'relation' => $person['STUDENT_RELATION'],
			'custody' => $person['CUSTODY'] === 'Y',
			'emergency' => $person['EMERGENCY'] === 'Y',
			'homePhone' => $person['ADDRESS_PHONE'],
			'details' => array_values( array_map( function( $detail )
			{
				return [ 'title' => $detail['TITLE'], 'value' => $detail['VALUE'] ];
			}, (array) $details ) ),
			// Contact Fields (Students > Contact Fields), when this file runs with AdminStudents.
			'fields' => function_exists( 'NextRecordFields' ) ? NextRecordFields( 'people_fields', $person ) : [],
		];
	}

	return $contacts;
}

/**
 * The student in the section: attendance counts this year and current grade
 *
 * @param array $section    Section row.
 * @param int   $student_id Student ID.
 *
 * @return array
 */
function _nextStudentInSection( $section, $student_id )
{
	$counts_RET = DBGet( "SELECT ac.ID,ac.SHORT_NAME,ac.TITLE,ac.STATE_CODE,COUNT(1) AS N
		FROM attendance_period ap
		JOIN attendance_codes ac ON ac.ID=ap.ATTENDANCE_CODE
		WHERE ap.STUDENT_ID='" . (int) $student_id . "'
		AND ap.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
		AND ap.SCHOOL_DATE BETWEEN '" . GetMP( GetFullYearMP(), 'START_DATE' ) . "' AND '" . DBDate() . "'
		GROUP BY ac.ID,ac.SHORT_NAME,ac.TITLE,ac.STATE_CODE,ac.SORT_ORDER
		ORDER BY ac.SORT_ORDER IS NULL,ac.SORT_ORDER,ac.SHORT_NAME" );

	$grade = null;

	$missing = 0;

	if ( $section['GRADE_SCALE_ID'] && UserMP() && AllowUse( 'Grades/Grades.php' ) )
	{
		$totals = FinalGradesQtrOrProCalculate( UserCoursePeriod(), UserMP() );

		$total = issetVal( $totals[ $student_id ][1], [] );

		$grade = [
			'percent' => isset( $total['GRADE_PERCENT'] ) ? (float) $total['GRADE_PERCENT'] : null,
			'letter' => issetVal( $total['GRADE_LETTER'] ),
		];

		// Due assignments of the quarter with no grade (count as 0 in the total).
		$missing = (int) DBGetOne( "SELECT COUNT(1)
			FROM gradebook_assignments ga
			WHERE ga.STAFF_ID='" . User( 'STAFF_ID' ) . "'
			AND (ga.COURSE_ID='" . (int) $section['COURSE_ID'] . "' OR ga.COURSE_PERIOD_ID='" . UserCoursePeriod() . "')
			AND ga.MARKING_PERIOD_ID='" . UserMP() . "'
			AND (ga.DUE_DATE IS NULL OR ga.DUE_DATE<='" . DBDate() . "')
			AND (ga.ASSIGNED_DATE IS NULL OR ga.ASSIGNED_DATE<='" . DBDate() . "')
			AND ga.POINTS>0
			AND NOT EXISTS(SELECT 1 FROM gradebook_grades g
				WHERE g.ASSIGNMENT_ID=ga.ASSIGNMENT_ID
				AND g.STUDENT_ID='" . (int) $student_id . "'
				AND g.COURSE_PERIOD_ID='" . UserCoursePeriod() . "'
				AND g.POINTS IS NOT NULL)" );
	}

	return [
		'coursePeriodId' => (int) $section['COURSE_PERIOD_ID'],
		'courseTitle' => $section['COURSE_TITLE'],
		'sectionCode' => $section['SHORT_NAME'],
		'attendance' => array_values( array_map( function( $count )
		{
			return [
				'shortName' => $count['SHORT_NAME'],
				'title' => $count['TITLE'],
				'stateCode' => $count['STATE_CODE'],
				'count' => (int) $count['N'],
			];
		}, (array) $counts_RET ) ),
		'gradebook' => $grade,
		'missing' => $missing,
	];
}

/**
 * The students the user may open a student card for
 *
 * Administrators: any student ever enrolled in the school, active or inactive.
 * Teachers: their students (main or secondary teacher) this school year,
 * dropped ones included.
 *
 * @param int[] $student_ids Student IDs.
 *
 * @return array `[ student ID => name ]` of the visible ones.
 */
function NextStudentsVisible( $student_ids )
{
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $student_ids ), function( $id )
	{
		return $id > 0 && $id < 2147483647;
	} ) ) );

	if ( ! $ids )
	{
		return [];
	}

	$in = implode( ',', array_slice( $ids, 0, 200 ) );

	if ( User( 'PROFILE' ) === 'admin' )
	{
		$where = "EXISTS (SELECT 1 FROM student_enrollment se
			WHERE se.STUDENT_ID=s.STUDENT_ID
			AND se.SCHOOL_ID='" . UserSchool() . "')";
	}
	else
	{
		$staff_id = (int) User( 'STAFF_ID' );

		$where = "EXISTS (SELECT 1 FROM schedule sch,course_periods cp
			WHERE sch.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			AND sch.STUDENT_ID=s.STUDENT_ID
			AND sch.SYEAR='" . UserSyear() . "'
			AND sch.SCHOOL_ID='" . UserSchool() . "'
			AND (cp.TEACHER_ID='" . $staff_id . "' OR cp.SECONDARY_TEACHER_ID='" . $staff_id . "'))";
	}

	$rows = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME
		FROM students s
		WHERE s.STUDENT_ID IN (" . $in . ")
		AND " . $where );

	$visible = [];

	foreach ( (array) $rows as $row )
	{
		$visible[ (int) $row['STUDENT_ID'] ] = trim( $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'] );
	}

	return $visible;
}
