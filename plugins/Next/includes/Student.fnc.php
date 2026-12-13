<?php
/**
 * Student card: what a teacher needs at a glance
 *
 * A teacher sees students scheduled in one of their sections this school year,
 * as RosarioSIS's student search does for teachers. Each part follows the
 * teacher's profile permissions on Students > Student Info tabs:
 * General Info (category 1) for the photo and enrollment, Addresses & Contacts
 * (category 3) for contacts.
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

	$staff_id = (int) User( 'STAFF_ID' );

	// One of the teacher's students (main or secondary teacher), this year.
	$is_my_student = DBGetOne( "SELECT 1
		FROM schedule s,course_periods cp
		WHERE s.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		AND s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND (cp.TEACHER_ID='" . $staff_id . "' OR cp.SECONDARY_TEACHER_ID='" . $staff_id . "')
		LIMIT 1" );

	if ( ! $is_my_student )
	{
		NextApiSend( 404, [ 'error' => 'student_not_found' ] );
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
 * Contacts: name, relation, custody / emergency, phone and other contact info
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function _nextStudentContacts( $student_id )
{
	$people_RET = DBGet( "SELECT p.PERSON_ID,p.FIRST_NAME,p.LAST_NAME,sjp.STUDENT_RELATION,sjp.CUSTODY,sjp.EMERGENCY,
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
