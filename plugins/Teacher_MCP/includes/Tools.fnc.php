<?php
/**
 * Teacher MCP tools
 *
 * Each tool runs as one teacher of the connector (teacher_id), with that
 * teacher's RosarioSIS permissions, through the Next portal's functions: same
 * checks and rules as Next and the classic screens (edit windows, rosters,
 * grade scales, hooks). Writes need the connector's permission.
 *
 * Errors raised by the Next functions (NextApiError) become tool errors.
 *
 * @package Teacher MCP plugin
 */

/**
 * A tool error, shown to Claude
 */
class TeacherMcpToolError extends Exception
{
}

/**
 * Tool definitions
 *
 * write: null (read), 'attendance', 'grades', 'sections' (attendance or grades), 'requests' or 'messages' (connector permission needed),
 * or 'interventions' (any connector: the intervention's team is the check).
 * messages: true for the message tools (connector CAN_MESSAGES, reading too).
 * teacher: false when the tool needs no teacher.
 * owner: runs as the connector's owner (course requests, Requests.fnc.php).
 * admin: runs as the connector's owner, who must be an administrator; no other
 * permission (student message accounts, StudentMessages.fnc.php).
 *
 * @return array
 */
function TeacherMcpTools()
{
	$cp = [ 'type' => 'integer', 'description' => 'Section (course period) ID, from list_sections or get_teaching_center.' ];

	$mp = [ 'type' => 'integer', 'description' => 'Quarter (marking period) ID. Omit for the current quarter.' ];

	$date = [ 'type' => 'string', 'description' => 'Date, YYYY-MM-DD. Omit for today (the school\'s date).' ];

	return [
		'list_teachers' => [
			'title' => 'List teachers',
			'description' => 'Teachers this connection acts for, and what Claude may change. Call first when there is more than one teacher: every other tool takes a teacher_id.',
			'teacher' => false,
			'write' => null,
			'properties' => [],
			'required' => [],
			'callback' => 'TeacherMcpToolListTeachers',
		],
		'get_teaching_center' => [
			'title' => 'Teaching center',
			'description' => 'The teacher\'s day: sections meeting on a date with period, room, student count, whether attendance is taken, and assignments to score.',
			'write' => null,
			'properties' => [ 'date' => $date ],
			'required' => [],
			'callback' => function( $args )
			{
				return NextTeachingCenter( TeacherMcpArgDate( $args, 'date' ) );
			},
		],
		'list_sections' => [
			'title' => 'List sections',
			'description' => 'All of the teacher\'s sections in the current quarter, with course, period, room, and whether they take attendance and have a grade book.',
			'write' => null,
			'properties' => [],
			'required' => [],
			'callback' => function( $args )
			{
				return [ 'sections' => NextSections() ];
			},
		],
		'get_roster' => [
			'title' => 'Get roster',
			'description' => 'Students in a section today: student_id, name, grade level.',
			'write' => null,
			'properties' => [ 'course_period_id' => $cp ],
			'required' => [ 'course_period_id' ],
			'callback' => 'TeacherMcpToolRoster',
		],
		'get_student' => [
			'title' => 'Get student',
			'description' => 'A student of the teacher: grade level, today\'s schedule, contacts, grades in all of their courses this quarter. With course_period_id, also attendance and grade in that section.',
			'write' => null,
			'properties' => [
				'student_id' => [ 'type' => 'integer', 'description' => 'Student ID, from get_roster.' ],
				'course_period_id' => $cp,
			],
			'required' => [ 'student_id' ],
			'callback' => function( $args )
			{
				return NextStudent( TeacherMcpArgInt( $args, 'student_id', true ), TeacherMcpArgInt( $args, 'course_period_id' ) );
			},
		],
		'get_attendance' => [
			'title' => 'Get attendance',
			'description' => 'Attendance of a section on a date: attendance codes (code_id, title, state), each student\'s current code and comment, whether it was taken and can still be edited. Read this before take_attendance to get the code IDs.',
			'write' => null,
			'properties' => [
				'course_period_id' => $cp,
				'date' => $date,
				'period_id' => [ 'type' => 'integer', 'description' => 'Period, when the section meets in several periods that day.' ],
				'category_id' => [ 'type' => 'integer', 'description' => 'Attendance category (0 or omit: regular attendance).' ],
			],
			'required' => [ 'course_period_id' ],
			'callback' => function( $args )
			{
				return NextAttendance(
					TeacherMcpArgInt( $args, 'course_period_id', true ),
					TeacherMcpArgDate( $args, 'date' ),
					TeacherMcpArgInt( $args, 'period_id' ),
					TeacherMcpArgInt( $args, 'category_id' )
				);
			},
		],
		'take_attendance' => [
			'title' => 'Take attendance',
			'description' => 'Save attendance for a section on a date; attendance is then taken. Either default_code_id (everyone, e.g. Present) with exceptions ' .
				'(the others, by student ID), or entries (one per student). Without default_code_id or entries, every student keeps the code already entered, ' .
				'else gets the office\'s or the school\'s default code. Codes set by the office are kept. Code IDs from get_attendance. ' .
				'Replies with a short summary (codes counted, absent students, office overrides); return "full" for the whole roster. ' .
				'For many sections at once, use save_sections.',
			'write' => 'attendance',
			'properties' => [
				'course_period_id' => $cp,
				'date' => $date,
				'period_id' => [ 'type' => 'integer', 'description' => 'Period, when the section meets in several periods that day.' ],
				'category_id' => [ 'type' => 'integer', 'description' => 'Attendance category (0 or omit: regular attendance).' ],
				'default_code_id' => [ 'type' => 'integer', 'description' => 'Code for every student not in exceptions.' ],
				'exceptions' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'integer' ], 'description' => 'Code IDs by student ID: {"10073": 1}.' ],
				'comments' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ], 'description' => 'Comments by student ID (up to 100 characters).' ],
				'return' => [ 'type' => 'string', 'enum' => [ 'summary', 'full' ], 'description' => 'summary (default) or full (the whole roster, as get_attendance).' ],
				'entries' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'properties' => [
							'student_id' => [ 'type' => 'integer' ],
							'code_id' => [ 'type' => 'integer', 'description' => 'Attendance code ID.' ],
							'comment' => [ 'type' => 'string', 'description' => 'Optional, up to 100 characters.' ],
						],
						'required' => [ 'student_id', 'code_id' ],
						'additionalProperties' => false,
					],
				],
			],
			'required' => [ 'course_period_id' ],
			'callback' => 'TeacherMcpToolTakeAttendance',
		],
		'get_gradebook' => [
			'title' => 'Get grade book',
			'description' => 'Grade book of a section for a quarter: categories (with weights), assignments (assignment_id, points, dates), each student\'s points and comments, and current totals.',
			'write' => null,
			'properties' => [ 'course_period_id' => $cp, 'marking_period_id' => $mp ],
			'required' => [ 'course_period_id' ],
			'callback' => function( $args )
			{
				return NextGradebook( TeacherMcpArgInt( $args, 'course_period_id', true ), TeacherMcpArgInt( $args, 'marking_period_id' ) );
			},
		],
		'get_assignment' => [
			'title' => 'Get assignment',
			'description' => 'One assignment: category, title, points, default points, description, dates, number of grades.',
			'write' => null,
			'properties' => [
				'course_period_id' => $cp,
				'assignment_id' => [ 'type' => 'integer' ],
				'marking_period_id' => $mp,
			],
			'required' => [ 'course_period_id', 'assignment_id' ],
			'callback' => function( $args )
			{
				return NextAssignment(
					TeacherMcpArgInt( $args, 'course_period_id', true ),
					TeacherMcpArgInt( $args, 'marking_period_id' ),
					TeacherMcpArgInt( $args, 'assignment_id', true )
				);
			},
		],
		'enter_grades' => [
			'title' => 'Enter grades',
			'description' => 'Save assignment grades: assignment_id with scores (and comments) by student ID, and/or grades (one entry per student and assignment). ' .
				'points: a number of points, "*" (excused), a percent like "85%", a letter grade, or "" to clear. Leave points out to change only the comment. ' .
				'For many sections at once, use save_sections.',
			'write' => 'grades',
			'properties' => [
				'course_period_id' => $cp,
				'marking_period_id' => $mp,
				'assignment_id' => [ 'type' => 'integer', 'description' => 'Assignment of scores and comments.' ],
				'scores' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => [ 'string', 'number' ] ], 'description' => 'Points by student ID: {"10066": 8}.' ],
				'comments' => [ 'type' => 'object', 'additionalProperties' => [ 'type' => 'string' ], 'description' => 'Comments by student ID.' ],
				'grades' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'properties' => [
							'student_id' => [ 'type' => 'integer' ],
							'assignment_id' => [ 'type' => 'integer' ],
							'points' => [ 'type' => [ 'string', 'number' ] ],
							'comment' => [ 'type' => 'string' ],
						],
						'required' => [ 'student_id', 'assignment_id' ],
						'additionalProperties' => false,
					],
				],
			],
			'required' => [ 'course_period_id' ],
			'callback' => 'TeacherMcpToolEnterGrades',
		],
		'save_assignment' => [
			'title' => 'Add or edit assignment',
			'description' => 'Add an assignment (no assignment_id) or edit one. When editing, fields left out keep their value. A new assignment needs title, points, and category_id or new_category.',
			'write' => 'grades',
			'properties' => [
				'course_period_id' => $cp,
				'marking_period_id' => $mp,
				'assignment_id' => [ 'type' => 'integer', 'description' => 'Omit to add an assignment.' ],
				'category_id' => [ 'type' => 'integer', 'description' => 'Category (assignment type) ID, from get_gradebook.' ],
				'new_category' => [
					'type' => 'object',
					'description' => 'Make a new category for this assignment, in place of category_id.',
					'properties' => [
						'title' => [ 'type' => 'string' ],
						'percent' => [ 'type' => 'number', 'description' => 'Percent of the final grade, when grades are weighted by category.' ],
					],
					'required' => [ 'title' ],
					'additionalProperties' => false,
				],
				'title' => [ 'type' => 'string' ],
				'points' => [ 'type' => 'integer', 'description' => 'Points possible (0 for extra credit).' ],
				'default_points' => [ 'type' => 'string', 'description' => 'Points given to students with no grade: a whole number, "*" (excused), or "" for none.' ],
				'weight' => [ 'type' => 'integer', 'description' => 'Assignment weight, when the teacher weights assignments.' ],
				'description' => [ 'type' => 'string' ],
				'assigned_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD or "".' ],
				'due_date' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD or "".' ],
				'submission' => [ 'type' => 'boolean', 'description' => 'Students can submit online.' ],
				'all_sections' => [ 'type' => 'boolean', 'description' => 'New assignment for all of the teacher\'s sections of the course.' ],
			],
			'required' => [ 'course_period_id' ],
			'callback' => 'TeacherMcpToolSaveAssignment',
		],
		'delete_assignment' => [
			'title' => 'Delete assignment',
			'description' => 'Delete an assignment and all of its grades. Cannot be undone: confirm with the user first.',
			'write' => 'grades',
			'destructive' => true,
			'properties' => [
				'course_period_id' => $cp,
				'assignment_id' => [ 'type' => 'integer' ],
				'marking_period_id' => $mp,
			],
			'required' => [ 'course_period_id', 'assignment_id' ],
			'callback' => function( $args )
			{
				NextAssignmentDelete( [
					'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
					'markingPeriodId' => TeacherMcpArgInt( $args, 'marking_period_id' ),
					'id' => TeacherMcpArgInt( $args, 'assignment_id', true ),
				] );

				return [ 'deleted' => true ];
			},
		],
		'save_category' => [
			'title' => 'Add or edit category',
			'description' => 'Add a grade book category (assignment type) for the section\'s course (no category_id), or edit one of the teacher\'s own. When editing, fields left out keep their value.',
			'write' => 'grades',
			'properties' => [
				'course_period_id' => $cp,
				'marking_period_id' => $mp,
				'category_id' => [ 'type' => 'integer', 'description' => 'Omit to add a category.' ],
				'title' => [ 'type' => 'string' ],
				'percent' => [ 'type' => [ 'number', 'string' ], 'description' => 'Percent of the final grade (0-100) when weighted by category, "" for none.' ],
				'sort_order' => [ 'type' => [ 'integer', 'string' ], 'description' => 'Whole number, "" for none.' ],
				'color' => [ 'type' => 'string', 'description' => '#rrggbb, "" for none.' ],
			],
			'required' => [ 'course_period_id' ],
			'callback' => 'TeacherMcpToolSaveCategory',
		],
		'delete_category' => [
			'title' => 'Delete category',
			'description' => 'Delete one of the teacher\'s categories. Only a category without assignments can be deleted.',
			'write' => 'grades',
			'destructive' => true,
			'properties' => [
				'course_period_id' => $cp,
				'category_id' => [ 'type' => 'integer' ],
				'marking_period_id' => $mp,
			],
			'required' => [ 'course_period_id', 'category_id' ],
			'callback' => function( $args )
			{
				NextAssignmentTypeDelete( [
					'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
					'markingPeriodId' => TeacherMcpArgInt( $args, 'marking_period_id' ),
					'id' => TeacherMcpArgInt( $args, 'category_id', true ),
				] );

				return [ 'deleted' => true ];
			},
		],
		'set_category_weighting' => [
			'title' => 'Weight grades by category',
			'description' => 'Turn "weight grades by category" on or off. A teacher setting: applies to all of the teacher\'s sections.',
			'write' => 'grades',
			'properties' => [
				'course_period_id' => $cp,
				'weighted' => [ 'type' => 'boolean' ],
			],
			'required' => [ 'course_period_id', 'weighted' ],
			'callback' => function( $args )
			{
				NextGradebookWeightSave( [
					'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
					'weighted' => ! empty( $args['weighted'] ),
				] );

				return [ 'weighted' => ! empty( $args['weighted'] ) ];
			},
		],
		'get_final_grades' => [
			'title' => 'Get final grades',
			'description' => 'Final (report card) grades of a section for a grading period: grade scale (grade_id, letter, GPA), each student\'s posted grade and percent, the grade book total, and whether grades can still be posted.',
			'write' => null,
			'properties' => [
				'course_period_id' => $cp,
				'marking_period_id' => [ 'type' => 'integer', 'description' => 'Grading period (quarter, semester, year, progress period). Omit for the current quarter.' ],
			],
			'required' => [ 'course_period_id' ],
			'callback' => function( $args )
			{
				return NextFinalGrades( TeacherMcpArgInt( $args, 'course_period_id', true ), TeacherMcpArgInt( $args, 'marking_period_id' ) );
			},
		],
		'post_final_grades' => [
			'title' => 'Post final grades',
			'description' => 'Post final grades during the grade posting window. Give grade_id (from get_final_grades) or percent (the letter comes from the grade scale); grade_id null with no percent clears the grade.',
			'write' => 'grades',
			'properties' => [
				'course_period_id' => $cp,
				'marking_period_id' => [ 'type' => 'integer', 'description' => 'Grading period. Omit for the current quarter.' ],
				'grades' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'properties' => [
							'student_id' => [ 'type' => 'integer' ],
							'grade_id' => [ 'type' => [ 'integer', 'null' ] ],
							'percent' => [ 'type' => [ 'number', 'string' ] ],
							'comment' => [ 'type' => 'string' ],
						],
						'required' => [ 'student_id' ],
						'additionalProperties' => false,
					],
				],
			],
			'required' => [ 'course_period_id', 'grades' ],
			'callback' => 'TeacherMcpToolPostFinalGrades',
		],
	] + TeacherMcpRequestTools() + TeacherMcpStudentTools() + TeacherMcpOfficeAttendanceTools() + TeacherMcpDepartmentTools() + TeacherMcpMessageTools() + TeacherMcpInterventionTools() + TeacherMcpStudentMessageTools() + TeacherMcpBulkTools();
}

/**
 * Tools this connector may use
 *
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpConnectorTools( $connector )
{
	$owner = TeacherMcpOwner( $connector );

	$admin = $owner && $owner['PROFILE'] === 'admin';

	return array_filter( TeacherMcpTools(), function( $tool ) use ( $connector, $admin )
	{
		if ( ! empty( $tool['admin'] ) )
		{
			// Student message accounts: any connector made by an administrator.
			return $admin;
		}

		if ( ! empty( $tool['owner'] ) )
		{
			// Administrators' tools: only with their permission.
			return isset( TeacherMcpConnectorOwnerPermissions( $connector )[ $tool['owner'] ] );
		}

		// Messages: private, read or sent only with the connector's permission.
		if ( ! empty( $tool['messages'] )
			&& ( ! isset( $connector['CAN_MESSAGES'] ) || $connector['CAN_MESSAGES'] !== 'Y' ) )
		{
			return false;
		}

		if ( empty( $connector['TEACHER_IDS'] )
			&& ( ! isset( $tool['teacher'] ) || $tool['teacher'] !== false ) )
		{
			// Course requests only: no teacher to act as.
			return false;
		}

		return empty( $tool['write'] )
			|| $tool['write'] === 'requests'
			|| ( $tool['write'] === 'grades' && $connector['CAN_GRADES'] === 'Y' )
			|| ( $tool['write'] === 'attendance' && $connector['CAN_ATTENDANCE'] === 'Y' )
			// save_sections: attendance and/or grades, checked again for each section.
			|| ( $tool['write'] === 'sections' && ( $connector['CAN_ATTENDANCE'] === 'Y' || $connector['CAN_GRADES'] === 'Y' ) )
			|| $tool['write'] === 'messages'
			// Interventions: the student's team is the check.
			|| $tool['write'] === 'interventions';
	} );
}

/**
 * Act as the connector's owner, for an administrator's tool
 *
 * The owner must be an administrator allowed in the permission's RosarioSIS
 * program (use to read, edit to write).
 *
 * @param array $connector Connector.
 * @param array $tool      Tool definition (owner: permission key).
 *
 * @throws TeacherMcpToolError
 */
function TeacherMcpActAsOwner( $connector, $tool )
{
	global $_ROSARIO;

	$permission = TeacherMcpOwnerPermissions()[ $tool['owner'] ];

	$_SESSION['STAFF_ID'] = (int) $connector['OWNER_STAFF_ID'];

	unset( $_ROSARIO['User'] );

	if ( User( 'PROFILE' ) !== 'admin' )
	{
		throw new TeacherMcpToolError( 'Only a connector made by an administrator can ' . $permission['what'] . '.' );
	}

	NextApiEnsureContext();

	if ( ! UserSchool() )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner has no school this school year.' );
	}

	$write = ! empty( $tool['write'] ) && $permission['write'];

	if ( ! AllowUse( $permission['program'] )
		|| ( $write && ! AllowEdit( $permission['program'] ) ) )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner is not allowed to ' . ( $write ? 'edit' : 'view' ) . ' ' .
			$permission['program_title'] . ' in RosarioSIS.' );
	}
}

/**
 * Act as the connector's owner, who must be an administrator (student message accounts)
 *
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 */
function TeacherMcpActAsAdmin( $connector )
{
	global $_ROSARIO;

	$_SESSION['STAFF_ID'] = (int) $connector['OWNER_STAFF_ID'];

	unset( $_ROSARIO['User'] );

	if ( User( 'PROFILE' ) !== 'admin' )
	{
		throw new TeacherMcpToolError( 'Only a connector made by an administrator can use student message accounts.' );
	}

	NextApiEnsureContext();

	if ( ! UserSchool() )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner has no school this school year.' );
	}
}

/**
 * Integer argument
 *
 * @param array  $args     Arguments.
 * @param string $name     Name.
 * @param bool   $required Required.
 *
 * @return int 0 when missing.
 */
function TeacherMcpArgInt( $args, $name, $required = false )
{
	if ( ! isset( $args[ $name ] ) || $args[ $name ] === '' )
	{
		if ( $required )
		{
			throw new TeacherMcpToolError( $name . ' is required.' );
		}

		return 0;
	}

	if ( ! is_numeric( $args[ $name ] ) || (int) $args[ $name ] != $args[ $name ] )
	{
		throw new TeacherMcpToolError( $name . ' must be a whole number.' );
	}

	return (int) $args[ $name ];
}

/**
 * Date argument, defaults to the (sim) date
 *
 * @param array  $args Arguments.
 * @param string $name Name.
 *
 * @return string YYYY-MM-DD.
 */
function TeacherMcpArgDate( $args, $name )
{
	if ( ! isset( $args[ $name ] ) || $args[ $name ] === '' )
	{
		return DBDate();
	}

	if ( ! NextApiIsDate( $args[ $name ] ) )
	{
		throw new TeacherMcpToolError( $name . ' must be a date, YYYY-MM-DD.' );
	}

	return $args[ $name ];
}

/**
 * Array of objects argument
 *
 * @param array  $args Arguments.
 * @param string $name Name.
 *
 * @return array
 */
function TeacherMcpArgList( $args, $name )
{
	if ( empty( $args[ $name ] ) || ! is_array( $args[ $name ] ) )
	{
		throw new TeacherMcpToolError( $name . ' must be a non-empty array.' );
	}

	foreach ( $args[ $name ] as $item )
	{
		if ( ! is_array( $item ) )
		{
			throw new TeacherMcpToolError( 'Each item of ' . $name . ' must be an object.' );
		}
	}

	return array_values( $args[ $name ] );
}

/**
 * list_teachers
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolListTeachers( $args, $connector )
{
	$teachers = [];

	foreach ( TeacherMcpConnectorTeachers( $connector ) as $staff_id => $name )
	{
		$teachers[] = [ 'teacher_id' => $staff_id, 'name' => $name ];
	}

	return [
		'teachers' => $teachers,
		'can_take_attendance' => $connector['CAN_ATTENDANCE'] === 'Y',
		'can_edit_grades' => $connector['CAN_GRADES'] === 'Y',
		'can_edit_course_requests' => $connector['CAN_REQUESTS'] === 'Y',
		'can_view_student_profiles_and_grades' => $connector['CAN_STUDENTS'] === 'Y',
		'can_add_office_absences' => $connector['CAN_OFFICE_ATTENDANCE'] === 'Y',
		'can_use_messages' => isset( $connector['CAN_MESSAGES'] ) && $connector['CAN_MESSAGES'] === 'Y',
		'school_year' => (int) Config( 'SYEAR' ) . '-' . ( (int) Config( 'SYEAR' ) + 1 ),
		'today' => DBDate(),
	];
}

/**
 * get_roster
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolRoster( $args )
{
	$section = NextApiSection( TeacherMcpArgInt( $args, 'course_period_id', true ) );

	return [
		'section' => NextApiSectionPayload( $section ),
		'date' => DBDate(),
		'students' => array_values( array_map( function( $s )
		{
			return [
				'student_id' => (int) $s['STUDENT_ID'],
				'name' => $s['FULL_NAME'],
				'grade' => $s['GRADE_SHORT'],
			];
		}, (array) NextApiRoster( DBDate() ) ) ),
	];
}

/**
 * take_attendance
 *
 * @param array $args Arguments.
 *
 * @return array Attendance after saving.
 */
function TeacherMcpToolTakeAttendance( $args )
{
	$course_period_id = TeacherMcpArgInt( $args, 'course_period_id', true );

	$date = TeacherMcpArgDate( $args, 'date' );

	list( $body, $summary ) = TeacherMcpAttendancePlan( $course_period_id, $date, $args );

	$full = isset( $args['return'] ) && $args['return'] === 'full';

	$fresh = NextAttendanceSave( $body, $full );

	return $full ? $fresh : [ 'course_period_id' => $course_period_id, 'date' => $date, 'taken' => true ] + $summary;
}

/**
 * enter_grades
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolEnterGrades( $args )
{
	$grades = isset( $args['assignment_id'] ) ? TeacherMcpGradeEntries( [ $args ] ) : [];

	foreach ( isset( $args['grades'] ) ? TeacherMcpArgList( $args, 'grades' ) : [] as $entry )
	{
		$clean = [
			'studentId' => TeacherMcpArgInt( $entry, 'student_id', true ),
			'assignmentId' => TeacherMcpArgInt( $entry, 'assignment_id', true ),
		];

		if ( array_key_exists( 'points', $entry ) )
		{
			$clean['points'] = $entry['points'] === null ? '' : (string) $entry['points'];
		}

		if ( array_key_exists( 'comment', $entry ) )
		{
			$clean['comment'] = (string) $entry['comment'];
		}

		$grades[] = $clean;
	}

	NextGradebookSave( [
		'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
		'markingPeriodId' => TeacherMcpArgInt( $args, 'marking_period_id' ),
		'grades' => $grades,
	], false );

	return [ 'saved' => count( $grades ) ];
}

/**
 * save_assignment: fields left out keep their value when editing
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolSaveAssignment( $args )
{
	$cp = TeacherMcpArgInt( $args, 'course_period_id', true );

	$mp = TeacherMcpArgInt( $args, 'marking_period_id' );

	$id = TeacherMcpArgInt( $args, 'assignment_id' );

	$body = [
		'coursePeriodId' => $cp,
		'markingPeriodId' => $mp,
		'id' => $id,
	];

	if ( $id )
	{
		$current = NextAssignment( $cp, $mp, $id );

		$current = $current['assignment'];

		$body += [
			'typeId' => $current['typeId'],
			'title' => $current['title'],
			'points' => $current['points'],
			'defaultPoints' => $current['defaultPoints'],
			'weight' => $current['weight'],
			'assignedDate' => $current['assignedDate'],
			'dueDate' => $current['dueDate'],
			'submission' => $current['submission'],
		];
	}

	$map = [
		'category_id' => 'typeId',
		'title' => 'title',
		'points' => 'points',
		'default_points' => 'defaultPoints',
		'weight' => 'weight',
		'description' => 'description',
		'assigned_date' => 'assignedDate',
		'due_date' => 'dueDate',
		'submission' => 'submission',
		'all_sections' => 'allSections',
	];

	foreach ( $map as $arg => $key )
	{
		if ( array_key_exists( $arg, $args ) )
		{
			$body[ $key ] = $args[ $arg ];
		}
	}

	if ( ! empty( $args['new_category'] ) && is_array( $args['new_category'] ) )
	{
		$body['newType'] = [
			'title' => (string) issetVal( $args['new_category']['title'], '' ),
			'percent' => isset( $args['new_category']['percent'] ) ? (string) $args['new_category']['percent'] : '',
		];
	}

	if ( ! $id && ! isset( $body['typeId'] ) && empty( $body['newType'] ) )
	{
		throw new TeacherMcpToolError( 'A new assignment needs category_id or new_category.' );
	}

	$saved = NextAssignmentSave( $body );

	return [ 'assignment_id' => $saved['assignmentId'], 'saved' => true ];
}

/**
 * save_category: fields left out keep their value when editing
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolSaveCategory( $args )
{
	$id = TeacherMcpArgInt( $args, 'category_id' );

	$body = [
		'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
		'markingPeriodId' => TeacherMcpArgInt( $args, 'marking_period_id' ),
		'id' => $id,
	];

	if ( $id )
	{
		// Ownership is checked by NextAssignmentTypeSave().
		$current = DBGet( "SELECT TITLE,SORT_ORDER,COLOR,FINAL_GRADE_PERCENT
			FROM gradebook_assignment_types
			WHERE ASSIGNMENT_TYPE_ID='" . $id . "'" );

		if ( $current )
		{
			$current = $current[1];

			$body += [
				'title' => $current['TITLE'],
				'sortOrder' => (string) $current['SORT_ORDER'],
				'color' => (string) $current['COLOR'],
				'percent' => $current['FINAL_GRADE_PERCENT'] === null || $current['FINAL_GRADE_PERCENT'] === '' ? '' :
					(string) round( (float) $current['FINAL_GRADE_PERCENT'] * 100, 3 ),
			];
		}
	}

	foreach ( [ 'title' => 'title', 'percent' => 'percent', 'sort_order' => 'sortOrder', 'color' => 'color' ] as $arg => $key )
	{
		if ( array_key_exists( $arg, $args ) )
		{
			$body[ $key ] = $args[ $arg ] === null ? '' : (string) $args[ $arg ];
		}
	}

	$saved = NextAssignmentTypeSave( $body );

	return [ 'category_id' => $saved['typeId'], 'saved' => true ];
}

/**
 * post_final_grades
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolPostFinalGrades( $args )
{
	$grades = [];

	foreach ( TeacherMcpArgList( $args, 'grades' ) as $entry )
	{
		$clean = [ 'studentId' => TeacherMcpArgInt( $entry, 'student_id', true ) ];

		foreach ( [ 'grade_id' => 'gradeId', 'percent' => 'percent', 'comment' => 'comment' ] as $arg => $key )
		{
			if ( array_key_exists( $arg, $entry ) )
			{
				$clean[ $key ] = $entry[ $arg ];
			}
		}

		$grades[] = $clean;
	}

	NextFinalGradesSave( [
		'coursePeriodId' => TeacherMcpArgInt( $args, 'course_period_id', true ),
		'markingPeriodId' => TeacherMcpArgInt( $args, 'marking_period_id' ),
		'grades' => $grades,
	] );

	return [ 'saved' => count( $grades ) ];
}
