<?php
/**
 * Students (admin): look up a student, then the student's profile:
 * General Info and the other student field categories, addresses and contacts,
 * schedule, grades with each grade book broken down by category and assignment.
 *
 * Scope is the admin's current school and school year, as in Students > Student Info.
 * Each part follows the admin's profile permissions on the matching RosarioSIS program:
 * Students > Student Info (and its tabs), Scheduling > Schedule, Grades > Student Grades.
 * Grade book totals come from RosarioSIS's own calculation, run as the section's
 * teacher (NextAsTeacher()), so they match the teacher's Gradebook and Student Grades.
 *
 * Requires Student.fnc.php and Gradebook.fnc.php.
 *
 * @package Next plugin
 */

/**
 * Admins with access to Students > Student Info only
 */
function NextAdminStudentsAllowed()
{
	if ( ! AllowUse( 'Students/Student.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}
}

/**
 * Find students of the school year
 *
 * Every word must match the first, middle or last name, the username or the student ID.
 *
 * @param string $query    Search text (raw).
 * @param int    $grade_id Grade level ID, 0 for all.
 * @param bool   $inactive Include students not enrolled on the (sim) date.
 * @param array  $extra    { where: SQL added to the WHERE (on students s), columns: students
 *                         columns to return in each student's "custom" (CUSTOM_ID) }.
 *
 * @return array
 */
function NextAdminStudentSearch( $query, $grade_id, $inactive, $extra = [] )
{
	NextAdminStudentsAllowed();

	$limit = 200;

	$where = '';

	foreach ( preg_split( '/[\s,]+/u', mb_strtolower( trim( mb_substr( $query, 0, 100 ) ) ) ) as $word )
	{
		if ( $word === '' )
		{
			continue;
		}

		$like = DBEscapeString( addcslashes( $word, '\\%_' ) );

		$where .= " AND (LOWER(s.FIRST_NAME) LIKE '%" . $like . "%'
			OR LOWER(s.LAST_NAME) LIKE '%" . $like . "%'
			OR LOWER(COALESCE(s.MIDDLE_NAME,'')) LIKE '%" . $like . "%'
			OR LOWER(COALESCE(s.USERNAME,''))='" . DBEscapeString( $word ) . "'" .
			( ctype_digit( $word ) && strlen( $word ) < 10 ? " OR s.STUDENT_ID='" . (int) $word . "'" : '' ) . ")";
	}

	if ( $grade_id )
	{
		$where .= " AND ssm.GRADE_ID='" . (int) $grade_id . "'";
	}

	$active_sql = "ssm.START_DATE<='" . DBDate() . "' AND (ssm.END_DATE IS NULL OR ssm.END_DATE>='" . DBDate() . "')";

	if ( ! $inactive )
	{
		$where .= " AND " . $active_sql;
	}

	// The student's latest enrollment in the school this year.
	$from = "FROM students s
		JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
			AND ssm.ID=(SELECT e.ID FROM student_enrollment e
				WHERE e.STUDENT_ID=s.STUDENT_ID
				AND e.SYEAR='" . UserSyear() . "'
				AND e.SCHOOL_ID='" . UserSchool() . "'
				ORDER BY e.START_DATE IS NULL,e.START_DATE DESC,e.ID DESC
				LIMIT 1)
		WHERE TRUE" . $where . issetVal( $extra['where'], '' );

	$columns = array_values( array_filter( (array) issetVal( $extra['columns'], [] ), function( $column )
	{
		return (bool) preg_match( '/^CUSTOM_\d+$/', $column );
	} ) );

	$total = (int) DBGetOne( "SELECT COUNT(1) " . $from );

	$students_RET = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.MIDDLE_NAME,s.LAST_NAME,s.NAME_SUFFIX,
		ssm.START_DATE,ssm.END_DATE,
		CASE WHEN " . $active_sql . " THEN 'Y' ELSE NULL END AS ACTIVE,
		(SELECT SHORT_NAME FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_SHORT,
		(SELECT SORT_ORDER FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_SORT" .
		( $columns ? ',s.' . implode( ',s.', $columns ) : '' ) . "
		" . $from . "
		ORDER BY LOWER(s.LAST_NAME),LOWER(s.FIRST_NAME),s.STUDENT_ID
		LIMIT " . $limit );

	$grades_RET = DBGet( "SELECT ID,TITLE,SHORT_NAME
		FROM school_gradelevels
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	return [
		'total' => $total,
		'limit' => $limit,
		'gradeLevels' => array_values( array_map( function( $grade )
		{
			return [ 'id' => (int) $grade['ID'], 'title' => $grade['TITLE'], 'shortName' => $grade['SHORT_NAME'] ];
		}, (array) $grades_RET ) ),
		'students' => array_values( array_map( function( $student ) use ( $columns )
		{
			$custom = [];

			foreach ( $columns as $column )
			{
				$custom[ $column ] = $student[ $column ];
			}

			return ( $columns ? [ 'custom' => $custom ] : [] ) + [
				'studentId' => (int) $student['STUDENT_ID'],
				'firstName' => $student['FIRST_NAME'],
				'middleName' => (string) $student['MIDDLE_NAME'],
				'lastName' => $student['LAST_NAME'],
				'nameSuffix' => (string) $student['NAME_SUFFIX'],
				'grade' => $student['GRADE_SHORT'],
				'active' => $student['ACTIVE'] === 'Y',
				'start' => $student['START_DATE'],
				'end' => $student['END_DATE'],
				'photo' => _nextStudentPhoto( $student['STUDENT_ID'] ),
			];
		}, (array) $students_RET ) ),
	];
}

/**
 * Student enrolled in the school this year, else 404
 *
 * @param int $student_id Student ID.
 *
 * @return array Student row with its latest enrollment of the year.
 */
function _nextAdminStudentRow( $student_id )
{
	NextAdminStudentsAllowed();

	$student = DBGet( "SELECT s.*,ssm.START_DATE,ssm.END_DATE,
		(SELECT TITLE FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_LEVEL,
		(SELECT SHORT_NAME FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_SHORT,
		(SELECT TITLE FROM student_enrollment_codes WHERE ID=ssm.ENROLLMENT_CODE) AS ENROLLMENT_CODE_TITLE,
		(SELECT TITLE FROM student_enrollment_codes WHERE ID=ssm.DROP_CODE) AS DROP_CODE_TITLE,
		(SELECT TITLE FROM attendance_calendars WHERE CALENDAR_ID=ssm.CALENDAR_ID) AS CALENDAR_TITLE
		FROM students s
		JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND ssm.SYEAR='" . UserSyear() . "'
		AND ssm.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY ssm.START_DATE IS NULL,ssm.START_DATE DESC,ssm.ID DESC
		LIMIT 1" );

	if ( ! $student )
	{
		NextApiSend( 404, [ 'error' => 'student_not_found' ] );
	}

	return $student[1];
}

/**
 * Student profile: identity, enrollment, fields, addresses, contacts, schedule
 *
 * Grades come separately (NextAdminStudentGrades()), per quarter.
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function NextAdminStudent( $student_id )
{
	$student = _nextAdminStudentRow( $student_id );

	$general = AllowUse( 'Students/Student.php&category_id=1' );

	$active = $student['START_DATE'] && $student['START_DATE'] <= DBDate()
		&& ( ! $student['END_DATE'] || $student['END_DATE'] >= DBDate() );

	$contacts_tab = AllowUse( 'Students/Student.php&category_id=3' );

	return [
		'studentId' => (int) $student['STUDENT_ID'],
		'firstName' => $student['FIRST_NAME'],
		'middleName' => (string) $student['MIDDLE_NAME'],
		'lastName' => $student['LAST_NAME'],
		'nameSuffix' => (string) $student['NAME_SUFFIX'],
		'gradeLevel' => $student['GRADE_LEVEL'],
		'grade' => $student['GRADE_SHORT'],
		'active' => $active,
		'photo' => $general ? _nextStudentPhoto( $student_id ) : null,
		'username' => $general ? $student['USERNAME'] : null,
		'lastLogin' => $general ? $student['LAST_LOGIN'] : null,
		'enrollment' => $general ? [
			'start' => $student['START_DATE'],
			'end' => $student['END_DATE'],
			'enrollmentCode' => $student['ENROLLMENT_CODE_TITLE'],
			'dropCode' => $student['DROP_CODE_TITLE'],
			'calendar' => $student['CALENDAR_TITLE'],
		] : null,
		'categories' => _nextAdminStudentCategories( $student ),
		'addresses' => $contacts_tab ? _nextAdminStudentAddresses( $student_id ) : null,
		'contacts' => $contacts_tab ? _nextStudentContacts( $student_id ) : null,
		'schedule' => AllowUse( 'Scheduling/Schedule.php' ) ? _nextAdminStudentSchedule( $student_id ) : null,
		'canGrades' => AllowUse( 'Grades/StudentGrades.php' ),
		'today' => DBDate(),
		'classicUrl' => 'Modules.php?modname=Students/Student.php&student_id=' . (int) $student_id,
	];
}

/**
 * Student field categories the admin can see, with their fields' values
 * (Students > Student Fields). Addresses & Contacts (3) has its own payload;
 * categories without fields (Comments, Food Service: program tabs) are left out.
 *
 * @param array $student Student row (students.*).
 *
 * @return array [ { id, title, fields: [ { id, title, type, value } ] } ]
 */
function _nextAdminStudentCategories( $student )
{
	$fields_RET = DBGet( "SELECT cf.ID,cf.TYPE,cf.TITLE,cf.SELECT_OPTIONS,cf.CATEGORY_ID,
		sfc.TITLE AS CATEGORY_TITLE
		FROM custom_fields cf
		JOIN student_field_categories sfc ON sfc.ID=cf.CATEGORY_ID
		WHERE cf.CATEGORY_ID<>'3'
		ORDER BY sfc.SORT_ORDER IS NULL,sfc.SORT_ORDER,sfc.ID,cf.SORT_ORDER IS NULL,cf.SORT_ORDER,cf.TITLE" );

	$categories = [];

	foreach ( (array) $fields_RET as $field )
	{
		$category_id = (int) $field['CATEGORY_ID'];

		if ( ! AllowUse( 'Students/Student.php&category_id=' . $category_id ) )
		{
			continue;
		}

		if ( ! isset( $categories[ $category_id ] ) )
		{
			$categories[ $category_id ] = [
				'id' => $category_id,
				'title' => ParseMLField( $field['CATEGORY_TITLE'] ),
				'fields' => [],
			];
		}

		$column = 'CUSTOM_' . (int) $field['ID'];

		$categories[ $category_id ]['fields'][] = [
			'id' => (int) $field['ID'],
			'title' => ParseMLField( $field['TITLE'] ),
			'type' => $field['TYPE'],
			'value' => _nextAdminFieldValue( $field, issetVal( $student[ $column ] ) ),
		];
	}

	return array_values( $categories );
}

/**
 * Field value as Student Info shows it
 *
 * @param array       $field Custom field row.
 * @param string|null $value Stored value.
 *
 * @return string|null Text; dates stay ISO; null when empty.
 */
function _nextAdminFieldValue( $field, $value )
{
	if ( $value === null || $value === '' )
	{
		return null;
	}

	switch ( $field['TYPE'] )
	{
		case 'radio':

			return $value === 'Y' ? _( 'Yes' ) : null;

		case 'multiple':

			// Stored as "||one||two||".
			$values = array_filter( explode( '||', $value ), 'strlen' );

			return $values ? implode( ', ', $values ) : null;

		case 'files':

			// File paths: not served here.
			return null;

		case 'select':
		case 'autos':
		case 'exports':

			// Options may be "value|label" (exports): show the label.
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $field['SELECT_OPTIONS'] ) as $option )
			{
				$pipe = mb_strpos( $option, '|' );

				if ( $pipe !== false && mb_substr( $option, 0, $pipe ) === $value )
				{
					return mb_substr( $option, $pipe + 1 );
				}
			}

			return $value;

		default:

			return (string) $value;
	}
}

/**
 * Values of the school's own fields of an address or a contact (Students > Address
 * Fields, Contact Fields), as Student Info shows them
 *
 * @param string $table address_fields or people_fields.
 * @param array  $row   address or people row (with its CUSTOM_ID columns).
 *
 * @return array [ { id, title, category, type, value } ]
 */
function NextRecordFields( $table, $row )
{
	static $fields = [];

	if ( ! isset( $fields[ $table ] ) )
	{
		$categories = $table === 'address_fields' ? 'address_field_categories' : 'people_field_categories';

		$fields[ $table ] = (array) DBGet( "SELECT f.ID,f.TYPE,f.TITLE,f.SELECT_OPTIONS,c.TITLE AS CATEGORY_TITLE
			FROM " . $table . " f
			LEFT JOIN " . $categories . " c ON c.ID=f.CATEGORY_ID
			ORDER BY c.SORT_ORDER IS NULL,c.SORT_ORDER,c.ID,f.SORT_ORDER IS NULL,f.SORT_ORDER,f.TITLE" );
	}

	$values = [];

	foreach ( $fields[ $table ] as $field )
	{
		$column = 'CUSTOM_' . (int) $field['ID'];

		$values[] = [
			'id' => (int) $field['ID'],
			'title' => ParseMLField( $field['TITLE'] ),
			'category' => ParseMLField( (string) $field['CATEGORY_TITLE'] ),
			'type' => $field['TYPE'],
			'value' => _nextAdminFieldValue( $field, isset( $row[ $column ] ) ? $row[ $column ] : null ),
		];
	}

	return $values;
}

/**
 * Student's addresses
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function _nextAdminStudentAddresses( $student_id )
{
	$addresses_RET = DBGet( "SELECT a.*,
		sja.RESIDENCE,sja.MAILING,sja.BUS_PICKUP,sja.BUS_DROPOFF
		FROM students_join_address sja
		JOIN address a ON a.ADDRESS_ID=sja.ADDRESS_ID
		WHERE sja.STUDENT_ID='" . (int) $student_id . "'
		AND sja.ADDRESS_ID<>'0'
		ORDER BY sja.RESIDENCE IS NULL,sja.ID" );

	return array_values( array_map( function( $address )
	{
		$mail = trim( $address['MAIL_ADDRESS'] . ' ' . $address['MAIL_CITY'] );

		return [
			'address' => $address['ADDRESS'],
			'city' => $address['CITY'],
			'state' => $address['STATE'],
			'zip' => $address['ZIPCODE'],
			'phone' => $address['PHONE'],
			'mailing' => $mail !== '' ? [
				'address' => $address['MAIL_ADDRESS'],
				'city' => $address['MAIL_CITY'],
				'state' => $address['MAIL_STATE'],
				'zip' => $address['MAIL_ZIPCODE'],
			] : null,
			'residence' => $address['RESIDENCE'] === 'Y',
			'mailingAddress' => $address['MAILING'] === 'Y',
			'busPickup' => $address['BUS_PICKUP'] === 'Y',
			'busDropoff' => $address['BUS_DROPOFF'] === 'Y',
			// Address Fields (Students > Address Fields).
			'fields' => NextRecordFields( 'address_fields', $address ),
		];
	}, (array) $addresses_RET ) );
}

/**
 * Every class of the school year, dropped ones included (Scheduling > Schedule)
 *
 * @param int $student_id Student ID.
 *
 * @return array [ { coursePeriodId, courseTitle, subject, sectionCode, room, teacher,
 *                   meetings: [ { period, periodTitle, days } ], term, start, end } ]
 */
function _nextAdminStudentSchedule( $student_id )
{
	$classes_RET = DBGet( "SELECT * FROM (SELECT s.COURSE_PERIOD_ID,s.START_DATE,s.END_DATE,
		c.TITLE AS COURSE_TITLE,cs.TITLE AS SUBJECT_TITLE,cp.SHORT_NAME,cp.ROOM,cp.GRADE_SCALE_ID,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST,st.TITLE AS TEACHER_TITLE,
		mp.MARKING_PERIOD_ID,mp.TITLE AS MP_TITLE,mp.SHORT_NAME AS MP_SHORT,mp.MP AS MP_TYPE,
		mp.START_DATE AS MP_START,mp.END_DATE AS MP_END,
		(SELECT MIN(sp.SORT_ORDER) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT
		FROM schedule s
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		LEFT JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=s.MARKING_PERIOD_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "') classes
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,MP_START,COURSE_TITLE,START_DATE" );

	if ( ! $classes_RET )
	{
		return [];
	}

	$cp_ids = implode( ',', array_unique( array_map( 'intval', array_column( $classes_RET, 'COURSE_PERIOD_ID' ) ) ) );

	$meetings_RET = DBGet( "SELECT cpsp.COURSE_PERIOD_ID,cpsp.DAYS,sp.SHORT_NAME,sp.TITLE
		FROM course_period_school_periods cpsp
		JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
		WHERE cpsp.COURSE_PERIOD_ID IN (" . $cp_ids . ")
		ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER,sp.TITLE" );

	$meetings = [];

	foreach ( (array) $meetings_RET as $meeting )
	{
		$meetings[ (int) $meeting['COURSE_PERIOD_ID'] ][] = [
			'period' => $meeting['SHORT_NAME'] ?: $meeting['TITLE'],
			'periodTitle' => $meeting['TITLE'],
			'days' => (string) $meeting['DAYS'],
		];
	}

	return array_values( array_map( function( $class ) use ( $meetings )
	{
		return [
			'coursePeriodId' => (int) $class['COURSE_PERIOD_ID'],
			'courseTitle' => ParseMLField( $class['COURSE_TITLE'] ),
			'subject' => ParseMLField( (string) $class['SUBJECT_TITLE'] ),
			'sectionCode' => $class['SHORT_NAME'],
			'room' => $class['ROOM'],
			'teacher' => trim( $class['TEACHER_FIRST'] . ' ' . $class['TEACHER_LAST'] ),
			'teacherShort' => trim( ( $class['TEACHER_TITLE'] ? $class['TEACHER_TITLE'] . ' ' : '' ) . $class['TEACHER_LAST'] ),
			'graded' => (bool) $class['GRADE_SCALE_ID'],
			'meetings' => issetVal( $meetings[ (int) $class['COURSE_PERIOD_ID'] ], [] ),
			'term' => $class['MARKING_PERIOD_ID'] ? [
				'id' => (int) $class['MARKING_PERIOD_ID'],
				'title' => $class['MP_TITLE'],
				'shortName' => $class['MP_SHORT'],
				'type' => $class['MP_TYPE'],
				'startDate' => $class['MP_START'],
				'endDate' => $class['MP_END'],
			] : null,
			'start' => $class['START_DATE'],
			'end' => $class['END_DATE'],
		];
	}, $classes_RET ) );
}

/**
 * Grades for a quarter: each graded course's grade book total and posted grade,
 * plus the report card: posted grades of the whole year, by marking period.
 *
 * @param int $student_id Student ID.
 * @param int $mp_id      Quarter ID, 0 for the current one.
 *
 * @return array
 */
function NextAdminStudentGrades( $student_id, $mp_id )
{
	_nextAdminStudentRow( $student_id );

	if ( ! AllowUse( 'Grades/StudentGrades.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	return NextStudentGradesData( $student_id, $mp_id );
}

/**
 * NextAdminStudentGrades() without its permission checks: the caller checks
 * (interventions: the student's team)
 *
 * @param int  $student_id  Student ID.
 * @param int  $mp_id       Quarter ID, 0 for the current one.
 * @param bool $report_card Add the report card.
 *
 * @return array
 */
function NextStudentGradesData( $student_id, $mp_id, $report_card = true )
{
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

	$grades = _nextStudentGrades( $student_id, $mp_id );

	$letter_percent = (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' );

	return [
		'markingPeriod' => $grades['markingPeriod'],
		'markingPeriods' => $quarters,
		'currentMarkingPeriodId' => (int) UserMP(),
		'showPercent' => $letter_percent >= 0,
		'showLetter' => $letter_percent <= 0,
		'courses' => array_map( function( $course )
		{
			unset( $course['mine'] );

			return $course;
		}, $grades['courses'] ),
		'reportCard' => $report_card ? _nextAdminStudentReportCard( $student_id ) : null,
	];
}

/**
 * Posted grades of the school year (student_report_card_grades), by course
 *
 * @param int $student_id Student ID.
 *
 * @return array { markingPeriods: [ { id, title, shortName, type } ], courses: [ { courseTitle, teacher, grades: { mpId: { letter, percent, comment } } } ] }
 */
function _nextAdminStudentReportCard( $student_id )
{
	$grades_RET = DBGet( "SELECT * FROM (SELECT srcg.MARKING_PERIOD_ID,srcg.COURSE_PERIOD_ID,srcg.COURSE_TITLE,
		srcg.GRADE_LETTER,srcg.GRADE_PERCENT,srcg.COMMENT,srcg.CREDIT_EARNED,
		st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST,
		(SELECT MIN(sp.SORT_ORDER) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=srcg.COURSE_PERIOD_ID AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT
		FROM student_report_card_grades srcg
		LEFT JOIN course_periods cp ON cp.COURSE_PERIOD_ID=srcg.COURSE_PERIOD_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		WHERE srcg.STUDENT_ID='" . (int) $student_id . "'
		AND srcg.SYEAR='" . UserSyear() . "'
		AND srcg.SCHOOL_ID='" . UserSchool() . "') grades
		ORDER BY PERIOD_SORT IS NULL,PERIOD_SORT,COURSE_TITLE" );

	$mps_RET = DBGet( "SELECT MARKING_PERIOD_ID,TITLE,SHORT_NAME,MP,START_DATE,END_DATE
		FROM school_marking_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND MP IN ('QTR','SEM','FY','PRO')
		ORDER BY START_DATE,END_DATE DESC" );

	$used = array_flip( array_map( 'intval', array_column( (array) $grades_RET, 'MARKING_PERIOD_ID' ) ) );

	$mps = [];

	foreach ( (array) $mps_RET as $mp )
	{
		// Quarters always; semesters, full year and progress periods once graded.
		if ( $mp['MP'] === 'QTR' || isset( $used[ (int) $mp['MARKING_PERIOD_ID'] ] ) )
		{
			$mps[] = [
				'id' => (int) $mp['MARKING_PERIOD_ID'],
				'title' => $mp['TITLE'],
				'shortName' => $mp['SHORT_NAME'],
				'type' => $mp['MP'],
				'endDate' => $mp['END_DATE'],
			];
		}
	}

	// Report card order: by end date, then the longer term after the shorter ones it closes.
	$rank = [ 'PRO' => 0, 'QTR' => 1, 'SEM' => 2, 'FY' => 3 ];

	usort( $mps, function( $a, $b ) use ( $rank )
	{
		return strcmp( $a['endDate'], $b['endDate'] ) ?: $rank[ $a['type'] ] - $rank[ $b['type'] ];
	} );

	$courses = [];

	foreach ( (array) $grades_RET as $grade )
	{
		$key = $grade['COURSE_PERIOD_ID'] ? 'cp' . $grade['COURSE_PERIOD_ID'] : 't' . $grade['COURSE_TITLE'];

		if ( ! isset( $courses[ $key ] ) )
		{
			$courses[ $key ] = [
				'coursePeriodId' => $grade['COURSE_PERIOD_ID'] ? (int) $grade['COURSE_PERIOD_ID'] : null,
				'courseTitle' => $grade['COURSE_TITLE'],
				'teacher' => trim( $grade['TEACHER_FIRST'] . ' ' . $grade['TEACHER_LAST'] ),
				'grades' => [],
			];
		}

		$courses[ $key ]['grades'][ (int) $grade['MARKING_PERIOD_ID'] ] = [
			'letter' => $grade['GRADE_LETTER'],
			'percent' => $grade['GRADE_PERCENT'] === null ? null : (float) $grade['GRADE_PERCENT'],
			'comment' => (string) $grade['COMMENT'],
		];
	}

	foreach ( $courses as &$course )
	{
		$course['grades'] = (object) $course['grades'];
	}

	return [
		'markingPeriods' => array_map( function( $mp )
		{
			unset( $mp['endDate'] );

			return $mp;
		}, $mps ),
		'courses' => array_values( $courses ),
	];
}

/**
 * One course's grade book for the student: categories (weights, percent) and
 * every assignment of the quarter with the student's score
 *
 * @param int $student_id       Student ID.
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Quarter ID, 0 for the current one.
 *
 * @return array
 */
function NextAdminStudentCourse( $student_id, $course_period_id, $mp_id )
{
	_nextAdminStudentRow( $student_id );

	if ( ! AllowUse( 'Grades/StudentGrades.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	return NextStudentCourseData( $student_id, $course_period_id, $mp_id );
}

/**
 * NextAdminStudentCourse() without its permission checks: the caller checks
 * (interventions: the student's team)
 *
 * @param int $student_id       Student ID.
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Quarter ID, 0 for the current one.
 *
 * @return array
 */
function NextStudentCourseData( $student_id, $course_period_id, $mp_id )
{
	$mp_id = NextGradebookMP( $mp_id );

	if ( ! $mp_id )
	{
		NextApiSend( 409, [ 'error' => 'no_marking_period' ] );
	}

	$course = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.COURSE_ID,cp.TEACHER_ID,cp.SHORT_NAME,cp.GRADE_SCALE_ID,
		c.TITLE AS COURSE_TITLE,st.FIRST_NAME AS TEACHER_FIRST,st.LAST_NAME AS TEACHER_LAST
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN staff st ON st.STAFF_ID=cp.TEACHER_ID
		WHERE cp.COURSE_PERIOD_ID='" . (int) $course_period_id . "'
		AND cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND EXISTS(SELECT 1 FROM schedule s
			WHERE s.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			AND s.STUDENT_ID='" . (int) $student_id . "')" );

	if ( ! $course )
	{
		NextApiSend( 404, [ 'error' => 'section_not_found' ] );
	}

	$course = $course[1];

	if ( ! $course['GRADE_SCALE_ID'] )
	{
		NextApiSend( 409, [ 'error' => 'no_gradebook' ] );
	}

	$teacher_id = (int) $course['TEACHER_ID'];

	$config = ProgramUserConfig( 'Gradebook', $teacher_id );

	// The teacher's assignments for the section (or all of the course's sections), Student Grades query.
	$assignments_RET = DBGet( "SELECT ga.ASSIGNMENT_ID,ga.ASSIGNMENT_TYPE_ID,ga.TITLE,ga.POINTS AS POINTS_POSSIBLE,ga.WEIGHT,
		ga.ASSIGNED_DATE,ga.DUE_DATE,gg.POINTS,gg.COMMENT,
		CASE WHEN (ga.ASSIGNED_DATE IS NULL OR '" . DBDate() . "'>=ga.ASSIGNED_DATE)
			AND (ga.DUE_DATE IS NULL OR '" . DBDate() . "'>=ga.DUE_DATE)
			OR '" . DBDate() . "'>(SELECT END_DATE FROM school_marking_periods WHERE MARKING_PERIOD_ID=ga.MARKING_PERIOD_ID)
		THEN 'Y' ELSE NULL END AS DUE
		FROM gradebook_assignments ga
		LEFT JOIN gradebook_grades gg ON gg.COURSE_PERIOD_ID='" . (int) $course_period_id . "'
			AND gg.ASSIGNMENT_ID=ga.ASSIGNMENT_ID
			AND gg.STUDENT_ID='" . (int) $student_id . "'
		WHERE (ga.COURSE_PERIOD_ID='" . (int) $course_period_id . "'
			OR ga.COURSE_ID='" . (int) $course['COURSE_ID'] . "' AND ga.STAFF_ID='" . $teacher_id . "')
		AND ga.MARKING_PERIOD_ID='" . (int) $mp_id . "'
		ORDER BY ga.DUE_DATE IS NULL,ga.DUE_DATE,ga.ASSIGNMENT_ID" );

	$type_ids = array_unique( array_map( 'intval', array_column( (array) $assignments_RET, 'ASSIGNMENT_TYPE_ID' ) ) );

	$types_RET = $type_ids ? DBGet( "SELECT ASSIGNMENT_TYPE_ID,TITLE,FINAL_GRADE_PERCENT,COLOR,SORT_ORDER
		FROM gradebook_assignment_types
		WHERE ASSIGNMENT_TYPE_ID IN (" . implode( ',', $type_ids ) . ")
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" ) : [];

	// Totals as the teacher's Gradebook computes them.
	$calc = NextAsTeacher( $teacher_id, $course_period_id, function() use ( $course_period_id, $mp_id, $student_id, $types_RET, $assignments_RET, $teacher_id )
	{
		$total = FinalGradesQtrOrProCalculate( $course_period_id, $mp_id );

		$points = FinalGradesGetAssignmentsPoints( $course_period_id, $mp_id );

		$by_type = [];

		foreach ( (array) $types_RET as $type )
		{
			$type_id = (int) $type['ASSIGNMENT_TYPE_ID'];

			$type_total = FinalGradesQtrOrProCalculate( $course_period_id, $mp_id, $type_id );

			$type_points = FinalGradesGetAssignmentsPoints( $course_period_id, $mp_id, $type_id );

			$by_type[ $type_id ] = [
				'percent' => isset( $type_total[ $student_id ][1]['GRADE_PERCENT'] ) ?
					(float) $type_total[ $student_id ][1]['GRADE_PERCENT'] : null,
				'points' => _nextAdminSumPoints( issetVal( $type_points[ $student_id ], [] ) ),
			];
		}

		$letters = [];

		foreach ( (array) $assignments_RET as $assignment )
		{
			if ( $assignment['POINTS'] !== null && $assignment['POINTS'] >= 0 && $assignment['POINTS_POSSIBLE'] > 0 )
			{
				$letters[ (int) $assignment['ASSIGNMENT_ID'] ] = _makeLetterGrade(
					$assignment['POINTS'] / $assignment['POINTS_POSSIBLE'],
					$course_period_id,
					$teacher_id
				);
			}
		}

		return [
			'total' => issetVal( $total[ $student_id ][1], [] ),
			'points' => _nextAdminSumPoints( issetVal( $points[ $student_id ], [] ) ),
			'byType' => $by_type,
			'letters' => $letters,
		];
	} );

	$letter_percent = (int) ProgramConfig( 'grades', 'GRADES_DOES_LETTER_PERCENT' );

	return [
		'coursePeriodId' => (int) $course_period_id,
		'courseTitle' => ParseMLField( $course['COURSE_TITLE'] ),
		'sectionCode' => $course['SHORT_NAME'],
		'teacher' => trim( $course['TEACHER_FIRST'] . ' ' . $course['TEACHER_LAST'] ),
		'markingPeriodId' => $mp_id,
		'weighted' => ! empty( $config['WEIGHT'] ),
		'weightAssignments' => ! empty( $config['WEIGHT_ASSIGNMENTS'] ),
		'showPercent' => $letter_percent >= 0,
		'showLetter' => $letter_percent <= 0,
		'total' => [
			'percent' => isset( $calc['total']['GRADE_PERCENT'] ) && $calc['total']['GRADE_PERCENT'] !== '' ?
				(float) $calc['total']['GRADE_PERCENT'] : null,
			'letter' => isset( $calc['total']['GRADE_LETTER'] ) && $calc['total']['GRADE_LETTER'] !== '' ?
				$calc['total']['GRADE_LETTER'] : null,
			'points' => $calc['points'],
		],
		'types' => array_values( array_map( function( $type ) use ( $calc )
		{
			$type_id = (int) $type['ASSIGNMENT_TYPE_ID'];

			return [
				'id' => $type_id,
				'title' => ParseMLField( $type['TITLE'] ),
				'color' => $type['COLOR'],
				'weight' => $type['FINAL_GRADE_PERCENT'] === null ? null : (float) $type['FINAL_GRADE_PERCENT'],
				'percent' => $calc['byType'][ $type_id ]['percent'],
				'points' => $calc['byType'][ $type_id ]['points'],
			];
		}, (array) $types_RET ) ),
		'assignments' => array_values( array_map( function( $a ) use ( $calc )
		{
			$points = $a['POINTS'] === null ? null : (float) $a['POINTS'];

			$due = $a['DUE'] === 'Y';

			if ( $points !== null && $points < 0 )
			{
				$status = 'excused';
			}
			elseif ( $points !== null )
			{
				$status = 'graded';
			}
			elseif ( $due && (float) $a['POINTS_POSSIBLE'] > 0 )
			{
				// Counts as 0 in the total.
				$status = 'missing';
			}
			else
			{
				$status = 'upcoming';
			}

			return [
				'id' => (int) $a['ASSIGNMENT_ID'],
				'typeId' => (int) $a['ASSIGNMENT_TYPE_ID'],
				'title' => $a['TITLE'],
				'possible' => (float) $a['POINTS_POSSIBLE'],
				'weight' => $a['WEIGHT'] === null ? null : (float) $a['WEIGHT'],
				'assignedDate' => $a['ASSIGNED_DATE'],
				'dueDate' => $a['DUE_DATE'],
				'points' => $points,
				'letter' => issetVal( $calc['letters'][ (int) $a['ASSIGNMENT_ID'] ] ),
				'comment' => (string) $a['COMMENT'],
				'status' => $status,
			];
		}, (array) $assignments_RET ) ),
	];
}

/**
 * Points earned and possible from FinalGradesGetAssignmentsPoints() rows
 *
 * @param array $rows Rows of one student.
 *
 * @return array|null { earned, possible }, null without rows.
 */
function _nextAdminSumPoints( $rows )
{
	if ( ! $rows )
	{
		return null;
	}

	$earned = $possible = 0;

	foreach ( (array) $rows as $row )
	{
		$earned += (float) $row['PARTIAL_POINTS'];

		$possible += (float) $row['PARTIAL_TOTAL'];
	}

	return [ 'earned' => round( $earned, 2 ), 'possible' => round( $possible, 2 ) ];
}
