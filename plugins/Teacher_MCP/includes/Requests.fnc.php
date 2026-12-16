<?php
/**
 * Teacher MCP: course request tools (Scheduling > Requests)
 *
 * Requests are administrators' work: these tools run as the connector's owner,
 * who must be an administrator, with their RosarioSIS permissions (Scheduling >
 * Requests: use to read, edit to change). The connector needs the "Edit course
 * requests" permission (CAN_REQUESTS); its teachers play no part.
 *
 * Same rules as Scheduling > Requests: one request per course per student,
 * in the owner's current school and school year, or a later school year
 * (school_year, after Rollover: TeacherMcpUseSchoolYear()), as RosarioSIS's
 * school year picker does.
 *
 * @package Teacher MCP plugin
 */

/**
 * Request tool definitions, merged into TeacherMcpTools()
 *
 * owner: run as the connector's owner, with the requests permission (TeacherMcpOwnerPermissions()).
 *
 * @return array
 */
function TeacherMcpRequestTools()
{
	$student = [ 'type' => 'integer', 'description' => 'Student ID, from find_students.' ];

	$year = [ 'school_year' => [ 'type' => 'integer', 'description' => 'School year to work in, by its first calendar year (2027 for 2027-2028). Omit for the current school year. A later year must exist (after Rollover); pass the same school_year to every request tool, course and term IDs differ between years.' ] ];

	$constraints = [
		'marking_period_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Term the request is for (null: any), from get_request_options.' ],
		'with_teacher_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Schedule with this teacher (null: any).' ],
		'not_teacher_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Not with this teacher (null: none).' ],
		'with_period_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'In this period (null: any).' ],
		'not_period_id' => [ 'type' => [ 'integer', 'null' ], 'description' => 'Not in this period (null: none).' ],
	];

	return [
		'get_request_options' => [
			'title' => 'Request options',
			'description' => 'Courses students can request (course_id, subject, how many requests and sections each has), grade levels, terms, periods and teachers for request constraints. Call before adding requests.',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => null,
			'properties' => $year,
			'required' => [],
			'callback' => 'TeacherMcpToolRequestOptions',
		],
		'find_students' => [
			'title' => 'Find students',
			'description' => 'Students enrolled in the school this year (today; in a later school_year: not dropped), by name and/or grade level, with how many course requests each has. Without a name, lists the whole grade level (or school).',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => null,
			'properties' => $year + [
				'name' => [ 'type' => 'string', 'description' => 'Part of the first or last name, or the student ID.' ],
				'grade_level' => [ 'type' => 'string', 'description' => 'Grade level short name (as in get_request_options), for example "10".' ],
				'without_requests' => [ 'type' => 'boolean', 'description' => 'Only students with no request yet.' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolFindStudents',
		],
		'get_student_requests' => [
			'title' => 'Get student requests',
			'description' => 'A student\'s course requests (request_id, course, constraints).',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => null,
			'properties' => $year + [ 'student_id' => $student ],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentRequests',
		],
		'save_student_requests' => [
			'title' => 'Save student requests',
			'description' => 'Change one student\'s course requests: add courses, change the constraints of requests, remove requests. A course the student already requests is not added twice. Returns the student\'s requests after the change.',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => 'requests',
			'destructive' => true,
			'properties' => $year + [
				'student_id' => $student,
				'add' => [
					'type' => 'array',
					'description' => 'Courses to request.',
					'items' => [
						'type' => 'object',
						'properties' => [ 'course_id' => [ 'type' => 'integer' ] ] + $constraints,
						'required' => [ 'course_id' ],
						'additionalProperties' => false,
					],
				],
				'update' => [
					'type' => 'array',
					'description' => 'Requests to change: only the fields sent change.',
					'items' => [
						'type' => 'object',
						'properties' => [ 'request_id' => [ 'type' => 'integer' ] ] + $constraints,
						'required' => [ 'request_id' ],
						'additionalProperties' => false,
					],
				],
				'remove' => [
					'type' => 'array',
					'description' => 'request_id of requests to delete.',
					'items' => [ 'type' => 'integer' ],
				],
			],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolSaveStudentRequests',
		],
		'add_course_requests' => [
			'title' => 'Add course requests',
			'description' => 'Request one course for many students at once (up to 1000). Students who already request it are skipped.',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => 'requests',
			'properties' => $year + [
				'course_id' => [ 'type' => 'integer' ],
				'student_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
			] + $constraints,
			'required' => [ 'course_id', 'student_ids' ],
			'callback' => 'TeacherMcpToolAddCourseRequests',
		],
		'remove_course_requests' => [
			'title' => 'Remove course requests',
			'description' => 'Delete the requests for one course of many students at once (up to 1000).',
			'teacher' => false,
			'owner' => 'requests',
			'years' => true,
			'write' => 'requests',
			'destructive' => true,
			'properties' => $year + [
				'course_id' => [ 'type' => 'integer' ],
				'student_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
			],
			'required' => [ 'course_id', 'student_ids' ],
			'callback' => 'TeacherMcpToolRemoveCourseRequests',
		],
	];
}

/**
 * Work in another school year (school_year): the current one or a later one
 *
 * As RosarioSIS's school year picker: the session's year changes, and User()
 * finds the owner's account of that year by username (staff IDs change at
 * Rollover); that account's permissions apply.
 *
 * @param array $args Arguments (school_year).
 * @param array $tool Tool definition.
 *
 * @throws TeacherMcpToolError
 */
function TeacherMcpUseSchoolYear( $args, $tool )
{
	global $_ROSARIO;

	$year = TeacherMcpArgInt( $args, 'school_year' );

	if ( ! $year || $year === (int) UserSyear() )
	{
		return;
	}

	$name = $year . '-' . ( $year + 1 );

	if ( $year < (int) Config( 'SYEAR' ) )
	{
		throw new TeacherMcpToolError( 'school_year must be the current school year (' . (int) Config( 'SYEAR' ) . ') or a later one.' );
	}

	if ( ! DBGetOne( "SELECT 1 FROM schools WHERE ID='" . (int) UserSchool() . "' AND SYEAR='" . $year . "'" ) )
	{
		throw new TeacherMcpToolError( 'School year ' . $name . ' does not exist for this school yet: roll the school over first (School > Rollover).' );
	}

	$_SESSION['UserSyear'] = (string) $year;

	unset( $_ROSARIO['User'], $_ROSARIO['AllowUse'], $_ROSARIO['AllowEdit'], $_SESSION['UserMP'], $_SESSION['UserCoursePeriod'] );

	if ( ! User( 'STAFF_ID' ) || User( 'PROFILE' ) !== 'admin' )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner has no administrator account in ' . $name . ': roll users over first (School > Rollover).' );
	}

	$permission = TeacherMcpOwnerPermissions()[ $tool['owner'] ];

	$write = ! empty( $tool['write'] ) && $permission['write'];

	if ( ! AllowUse( $permission['program'] )
		|| ( $write && ! AllowEdit( $permission['program'] ) ) )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner is not allowed to ' . ( $write ? 'edit' : 'view' ) . ' ' .
			$permission['program_title'] . ' in ' . $name . '.' );
	}
}

/**
 * Enrolled students: today in the current school year; in a later one, not dropped
 * (nobody is enrolled "today" in a year that has not started)
 *
 * @return string SQL condition on se (student_enrollment).
 */
function _teacherMcpRequestEnrolledSQL()
{
	if ( (int) UserSyear() > (int) Config( 'SYEAR' ) )
	{
		return "(se.END_DATE IS NULL OR se.END_DATE>=se.START_DATE)";
	}

	return "se.START_DATE<='" . DBDate() . "'
		AND (se.END_DATE IS NULL OR se.END_DATE>='" . DBDate() . "')";
}

/**
 * Valid IDs for request fields, of the current school and year
 *
 * @return array [ field => [ id => title ] ]
 */
function _teacherMcpRequestLookups()
{
	static $lookups = null;

	if ( $lookups !== null )
	{
		return $lookups;
	}

	$lookups = [ 'course' => [], 'subject' => [], 'teacher' => [], 'period' => [], 'marking_period' => [] ];

	foreach ( (array) DBGet( "SELECT COURSE_ID,TITLE,SUBJECT_ID FROM courses
		WHERE SYEAR='" . UserSyear() . "' AND SCHOOL_ID='" . UserSchool() . "'" ) as $row )
	{
		$lookups['course'][ (int) $row['COURSE_ID'] ] = ParseMLField( $row['TITLE'] );

		$lookups['subject'][ (int) $row['COURSE_ID'] ] = (int) $row['SUBJECT_ID'];
	}

	foreach ( (array) DBGet( "SELECT STAFF_ID,FIRST_NAME,LAST_NAME FROM staff
		WHERE SYEAR='" . UserSyear() . "' AND PROFILE='teacher'
		AND (SCHOOLS IS NULL OR SCHOOLS='' OR position('," . UserSchool() . ",' IN SCHOOLS)>0)" ) as $row )
	{
		$lookups['teacher'][ (int) $row['STAFF_ID'] ] = $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'];
	}

	foreach ( (array) DBGet( "SELECT PERIOD_ID,TITLE FROM school_periods
		WHERE SYEAR='" . UserSyear() . "' AND SCHOOL_ID='" . UserSchool() . "'" ) as $row )
	{
		$lookups['period'][ (int) $row['PERIOD_ID'] ] = ParseMLField( $row['TITLE'] );
	}

	foreach ( (array) DBGet( "SELECT MARKING_PERIOD_ID,TITLE FROM school_marking_periods
		WHERE SYEAR='" . UserSyear() . "' AND SCHOOL_ID='" . UserSchool() . "'
		AND MP IN ('FY','SEM','QTR')" ) as $row )
	{
		$lookups['marking_period'][ (int) $row['MARKING_PERIOD_ID'] ] = $row['TITLE'];
	}

	return $lookups;
}

/**
 * Constraint columns from tool arguments: only those sent
 *
 * @param array $item Arguments.
 *
 * @throws TeacherMcpToolError
 *
 * @return array [ COLUMN => int|'' ]
 */
function _teacherMcpRequestConstraints( $item )
{
	$lookups = _teacherMcpRequestLookups();

	$fields = [
		'marking_period_id' => [ 'MARKING_PERIOD_ID', 'marking_period' ],
		'with_teacher_id' => [ 'WITH_TEACHER_ID', 'teacher' ],
		'not_teacher_id' => [ 'NOT_TEACHER_ID', 'teacher' ],
		'with_period_id' => [ 'WITH_PERIOD_ID', 'period' ],
		'not_period_id' => [ 'NOT_PERIOD_ID', 'period' ],
	];

	$columns = [];

	foreach ( $fields as $arg => list( $column, $lookup ) )
	{
		if ( ! array_key_exists( $arg, $item ) )
		{
			continue;
		}

		if ( $item[ $arg ] === null || $item[ $arg ] === '' || $item[ $arg ] === 0 )
		{
			$columns[ $column ] = '';

			continue;
		}

		$id = TeacherMcpArgInt( $item, $arg );

		if ( ! isset( $lookups[ $lookup ][ $id ] ) )
		{
			throw new TeacherMcpToolError( 'Unknown ' . $arg . ' ' . $id . ' (see get_request_options).' );
		}

		$columns[ $column ] = $id;
	}

	return $columns;
}

/**
 * The student, enrolled in the school this year
 *
 * @param int $student_id Student ID.
 *
 * @throws TeacherMcpToolError
 *
 * @return array Student row.
 */
function _teacherMcpRequestStudent( $student_id )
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
		throw new TeacherMcpToolError( 'Student ' . (int) $student_id . ' is not enrolled in this school this school year.' );
	}

	return $student[1];
}

/**
 * A student's requests
 *
 * @param int $student_id Student ID.
 *
 * @return array
 */
function _teacherMcpRequestList( $student_id )
{
	$lookups = _teacherMcpRequestLookups();

	$rows = DBGet( "SELECT REQUEST_ID,COURSE_ID,MARKING_PERIOD_ID,WITH_TEACHER_ID,NOT_TEACHER_ID,WITH_PERIOD_ID,NOT_PERIOD_ID
		FROM schedule_requests
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY REQUEST_ID" );

	$name = function( $lookup, $id ) use ( $lookups )
	{
		return $id ? issetVal( $lookups[ $lookup ][ (int) $id ], '#' . $id ) : null;
	};

	$id = function( $value )
	{
		return $value ? (int) $value : null;
	};

	return array_map( function( $r ) use ( $name, $id )
	{
		return [
			'request_id' => (int) $r['REQUEST_ID'],
			'course_id' => (int) $r['COURSE_ID'],
			'course' => $name( 'course', $r['COURSE_ID'] ),
			'marking_period_id' => $id( $r['MARKING_PERIOD_ID'] ),
			'marking_period' => $name( 'marking_period', $r['MARKING_PERIOD_ID'] ),
			'with_teacher_id' => $id( $r['WITH_TEACHER_ID'] ),
			'with_teacher' => $name( 'teacher', $r['WITH_TEACHER_ID'] ),
			'not_teacher_id' => $id( $r['NOT_TEACHER_ID'] ),
			'not_teacher' => $name( 'teacher', $r['NOT_TEACHER_ID'] ),
			'with_period_id' => $id( $r['WITH_PERIOD_ID'] ),
			'with_period' => $name( 'period', $r['WITH_PERIOD_ID'] ),
			'not_period_id' => $id( $r['NOT_PERIOD_ID'] ),
			'not_period' => $name( 'period', $r['NOT_PERIOD_ID'] ),
		];
	}, array_values( (array) $rows ) );
}

/**
 * Insert a request unless the student already requests the course
 *
 * @param int   $student_id  Student ID.
 * @param int   $course_id   Course ID.
 * @param array $constraints Constraint columns.
 *
 * @return bool Added.
 */
function _teacherMcpRequestAdd( $student_id, $course_id, $constraints )
{
	$lookups = _teacherMcpRequestLookups();

	if ( DBGetOne( "SELECT 1 FROM schedule_requests
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STUDENT_ID='" . (int) $student_id . "'
		AND COURSE_ID='" . (int) $course_id . "'" ) )
	{
		return false;
	}

	DBInsert( 'schedule_requests', [
		'SYEAR' => UserSyear(),
		'SCHOOL_ID' => UserSchool(),
		'STUDENT_ID' => (int) $student_id,
		'SUBJECT_ID' => $lookups['subject'][ (int) $course_id ],
		'COURSE_ID' => (int) $course_id,
	] + array_filter( $constraints, 'strlen' ) );

	return true;
}

/**
 * Course ID argument, of this school and year
 *
 * @param array $args Arguments.
 *
 * @throws TeacherMcpToolError
 *
 * @return int
 */
function _teacherMcpRequestCourse( $args )
{
	$course_id = TeacherMcpArgInt( $args, 'course_id', true );

	if ( ! isset( _teacherMcpRequestLookups()['course'][ $course_id ] ) )
	{
		throw new TeacherMcpToolError( 'Unknown course_id ' . $course_id . ' (see get_request_options).' );
	}

	return $course_id;
}

/**
 * Student IDs argument: enrolled in the school this year
 *
 * @param array $args Arguments.
 *
 * @throws TeacherMcpToolError
 *
 * @return array [ valid IDs, unknown IDs ]
 */
function _teacherMcpRequestStudentIds( $args )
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

	$enrolled = array_map( 'intval', array_column( (array) DBGet( "SELECT DISTINCT STUDENT_ID
		FROM student_enrollment
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STUDENT_ID IN (" . implode( ',', $ids ? $ids : [ 0 ] ) . ")" ), 'STUDENT_ID' ) );

	return [ array_values( array_intersect( $ids, $enrolled ) ), array_values( array_diff( $ids, $enrolled ) ) ];
}

/**
 * get_request_options
 *
 * @return array
 */
function TeacherMcpToolRequestOptions()
{
	$courses = DBGet( "SELECT c.COURSE_ID,c.TITLE,c.SHORT_NAME,cs.TITLE AS SUBJECT,
		(SELECT COUNT(*) FROM schedule_requests r WHERE r.COURSE_ID=c.COURSE_ID AND r.SYEAR=c.SYEAR AND r.SCHOOL_ID=c.SCHOOL_ID) AS REQUESTS,
		(SELECT COUNT(*) FROM course_periods cp WHERE cp.COURSE_ID=c.COURSE_ID AND cp.SYEAR=c.SYEAR AND cp.SCHOOL_ID=c.SCHOOL_ID) AS SECTIONS
		FROM courses c
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		WHERE c.SYEAR='" . UserSyear() . "'
		AND c.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY cs.SORT_ORDER IS NULL,cs.SORT_ORDER,cs.TITLE,c.TITLE" );

	$grades = DBGet( "SELECT ID,SHORT_NAME,TITLE FROM school_gradelevels
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER" );

	$lookups = _teacherMcpRequestLookups();

	$list = function( $map, $key )
	{
		$out = [];

		foreach ( $map as $id => $title )
		{
			$out[] = [ $key => $id, 'title' => $title ];
		}

		return $out;
	};

	return [
		'school_year' => (int) UserSyear() . '-' . ( (int) UserSyear() + 1 ),
		'courses' => array_map( function( $c )
		{
			return [
				'course_id' => (int) $c['COURSE_ID'],
				'title' => ParseMLField( $c['TITLE'] ),
				'short_name' => $c['SHORT_NAME'],
				'subject' => ParseMLField( (string) $c['SUBJECT'] ),
				'requests' => (int) $c['REQUESTS'],
				'sections' => (int) $c['SECTIONS'],
			];
		}, array_values( (array) $courses ) ),
		'grade_levels' => array_map( function( $g )
		{
			return [ 'short_name' => $g['SHORT_NAME'], 'title' => $g['TITLE'] ];
		}, array_values( (array) $grades ) ),
		'terms' => $list( $lookups['marking_period'], 'marking_period_id' ),
		'periods' => $list( $lookups['period'], 'period_id' ),
		'teachers' => $list( $lookups['teacher'], 'teacher_id' ),
	];
}

/**
 * find_students
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolFindStudents( $args )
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

	if ( ! empty( $args['without_requests'] ) )
	{
		$where .= " AND NOT EXISTS (SELECT 1 FROM schedule_requests r
			WHERE r.STUDENT_ID=s.STUDENT_ID AND r.SYEAR=se.SYEAR AND r.SCHOOL_ID=se.SCHOOL_ID)";
	}

	$rows = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,sg.SHORT_NAME AS GRADE,
		(SELECT COUNT(*) FROM schedule_requests r
			WHERE r.STUDENT_ID=s.STUDENT_ID AND r.SYEAR=se.SYEAR AND r.SCHOOL_ID=se.SCHOOL_ID) AS REQUESTS
		FROM students s
		JOIN student_enrollment se ON se.STUDENT_ID=s.STUDENT_ID
		LEFT JOIN school_gradelevels sg ON sg.ID=se.GRADE_ID
		WHERE se.SYEAR='" . UserSyear() . "'
		AND se.SCHOOL_ID='" . UserSchool() . "'
		AND " . _teacherMcpRequestEnrolledSQL() . $where . "
		ORDER BY s.LAST_NAME,s.FIRST_NAME
		LIMIT 1001" );

	$students = array_map( function( $s )
	{
		return [
			'student_id' => (int) $s['STUDENT_ID'],
			'name' => $s['LAST_NAME'] . ', ' . $s['FIRST_NAME'],
			'grade_level' => $s['GRADE'],
			'requests' => (int) $s['REQUESTS'],
		];
	}, array_values( (array) $rows ) );

	return [
		'students' => array_slice( $students, 0, 1000 ),
		'more' => count( $students ) > 1000,
	];
}

/**
 * get_student_requests
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentRequests( $args )
{
	$student = _teacherMcpRequestStudent( TeacherMcpArgInt( $args, 'student_id', true ) );

	return [
		'student' => [
			'student_id' => (int) $student['STUDENT_ID'],
			'name' => $student['LAST_NAME'] . ', ' . $student['FIRST_NAME'],
			'grade_level' => $student['GRADE'],
		],
		'requests' => _teacherMcpRequestList( $student['STUDENT_ID'] ),
	];
}

/**
 * save_student_requests: everything is checked before anything is written
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolSaveStudentRequests( $args )
{
	$student = _teacherMcpRequestStudent( TeacherMcpArgInt( $args, 'student_id', true ) );

	$student_id = (int) $student['STUDENT_ID'];

	$own = [];

	foreach ( _teacherMcpRequestList( $student_id ) as $request )
	{
		$own[ $request['request_id'] ] = true;
	}

	$adds = $updates = $removes = [];

	foreach ( (array) issetVal( $args['add'], [] ) as $item )
	{
		if ( ! is_array( $item ) )
		{
			throw new TeacherMcpToolError( 'Each item of add must be an object.' );
		}

		$adds[] = [ _teacherMcpRequestCourse( $item ), _teacherMcpRequestConstraints( $item ) ];
	}

	foreach ( (array) issetVal( $args['update'], [] ) as $item )
	{
		if ( ! is_array( $item ) )
		{
			throw new TeacherMcpToolError( 'Each item of update must be an object.' );
		}

		$request_id = TeacherMcpArgInt( $item, 'request_id', true );

		if ( ! isset( $own[ $request_id ] ) )
		{
			throw new TeacherMcpToolError( 'Request ' . $request_id . ' is not one of this student\'s requests.' );
		}

		$updates[ $request_id ] = _teacherMcpRequestConstraints( $item );
	}

	foreach ( (array) issetVal( $args['remove'], [] ) as $request_id )
	{
		if ( ! isset( $own[ (int) $request_id ] ) )
		{
			throw new TeacherMcpToolError( 'Request ' . (int) $request_id . ' is not one of this student\'s requests.' );
		}

		$removes[] = (int) $request_id;
	}

	if ( ! $adds && ! $updates && ! $removes )
	{
		throw new TeacherMcpToolError( 'Nothing to change: send add, update or remove.' );
	}

	$where = function( $request_id ) use ( $student_id )
	{
		return [
			'REQUEST_ID' => (int) $request_id,
			'STUDENT_ID' => $student_id,
			'SYEAR' => UserSyear(),
			'SCHOOL_ID' => UserSchool(),
		];
	};

	db_trans_start();

	if ( $removes )
	{
		DBQuery( "DELETE FROM schedule_requests
			WHERE STUDENT_ID='" . $student_id . "'
			AND SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND REQUEST_ID IN (" . implode( ',', $removes ) . ")" );
	}

	foreach ( $updates as $request_id => $columns )
	{
		if ( $columns && ! in_array( $request_id, $removes, true ) )
		{
			DBUpdate( 'schedule_requests', $columns + [ 'UPDATED_AT' => DBEscapeString( date( 'Y-m-d H:i:s' ) ) ], $where( $request_id ) );
		}
	}

	$added = $skipped = [];

	foreach ( $adds as list( $course_id, $constraints ) )
	{
		$title = _teacherMcpRequestLookups()['course'][ $course_id ];

		if ( _teacherMcpRequestAdd( $student_id, $course_id, $constraints ) )
		{
			$added[] = $title;
		}
		else
		{
			$skipped[] = $title;
		}
	}

	db_trans_commit();

	return [
		'added' => $added,
		'already_requested' => $skipped,
		'updated' => count( $updates ),
		'removed' => count( $removes ),
		'requests' => _teacherMcpRequestList( $student_id ),
	];
}

/**
 * add_course_requests
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolAddCourseRequests( $args )
{
	$course_id = _teacherMcpRequestCourse( $args );

	$constraints = _teacherMcpRequestConstraints( $args );

	list( $ids, $unknown ) = _teacherMcpRequestStudentIds( $args );

	$added = 0;

	db_trans_start();

	foreach ( $ids as $student_id )
	{
		$added += _teacherMcpRequestAdd( $student_id, $course_id, $constraints ) ? 1 : 0;
	}

	db_trans_commit();

	return [
		'course' => _teacherMcpRequestLookups()['course'][ $course_id ],
		'added' => $added,
		'already_requested' => count( $ids ) - $added,
		'not_enrolled' => $unknown,
		'course_requests_now' => (int) DBGetOne( "SELECT COUNT(*) FROM schedule_requests
			WHERE COURSE_ID='" . $course_id . "' AND SYEAR='" . UserSyear() . "' AND SCHOOL_ID='" . UserSchool() . "'" ),
	];
}

/**
 * remove_course_requests
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolRemoveCourseRequests( $args )
{
	$course_id = _teacherMcpRequestCourse( $args );

	list( $ids, $unknown ) = _teacherMcpRequestStudentIds( $args );

	$removed = 0;

	if ( $ids )
	{
		$removed = (int) DBGetOne( "SELECT COUNT(*) FROM schedule_requests
			WHERE COURSE_ID='" . $course_id . "'
			AND SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND STUDENT_ID IN (" . implode( ',', $ids ) . ")" );

		DBQuery( "DELETE FROM schedule_requests
			WHERE COURSE_ID='" . $course_id . "'
			AND SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND STUDENT_ID IN (" . implode( ',', $ids ) . ")" );
	}

	return [
		'course' => _teacherMcpRequestLookups()['course'][ $course_id ],
		'removed' => $removed,
		'not_enrolled' => $unknown,
		'course_requests_now' => (int) DBGetOne( "SELECT COUNT(*) FROM schedule_requests
			WHERE COURSE_ID='" . $course_id . "' AND SYEAR='" . UserSyear() . "' AND SCHOOL_ID='" . UserSchool() . "'" ),
	];
}
