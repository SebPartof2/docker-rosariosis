<?php
/**
 * Teacher MCP: student profile and grade tools (administrators)
 *
 * The same views as Next's Students pages for administrators: search the
 * school's students, then a student's profile (General Info and other field
 * categories, enrollment, addresses and contacts, schedule) and grades (grade
 * book per course this quarter, posted report card grades, one course's
 * assignments), and the graduation audit of Next's Graduation page.
 *
 * These tools run as the connector's owner, who must be an administrator, with
 * their RosarioSIS permissions: Students > Student Info (and its tabs),
 * Scheduling > Schedule, Grades > Student Grades (graduation too). The connector needs the
 * "View student profiles and grades" permission (CAN_STUDENTS).
 *
 * @package Teacher MCP plugin
 */

/**
 * Student tool definitions, merged into TeacherMcpTools()
 *
 * @return array
 */
function TeacherMcpStudentTools()
{
	$student = [ 'type' => 'integer', 'description' => 'Student ID, from search_students.' ];

	$mp = [ 'type' => 'integer', 'description' => 'Quarter (marking_period_id); omit for the current one. get_student_grades lists the quarters.' ];

	return [
		'search_students' => [
			'title' => 'Search students',
			'description' => 'Find students of the school this school year (any student, not only a teacher\'s). Every word must match the first, middle or last name, the username, or the student ID. Returns at most 200, with the total; also lists the grade levels.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [
				'query' => [ 'type' => 'string', 'description' => 'Name words, username or student ID; empty for everyone.' ],
				'grade_level' => [ 'type' => 'string', 'description' => 'Grade level short name or title, for example "10".' ],
				'include_inactive' => [ 'type' => 'boolean', 'description' => 'Also students not enrolled today (dropped, or not started yet).' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolSearchStudents',
		],
		'get_student_profile' => [
			'title' => 'Get student profile',
			'description' => 'A student\'s profile, as in Students > Student Info: name, grade level, enrollment, the student field categories (General Info, Medical and the school\'s own fields), addresses and contacts, and the year\'s schedule. Parts the connector\'s owner may not see in RosarioSIS come back null.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [ 'student_id' => $student ],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentProfile',
		],
		'get_student_grades' => [
			'title' => 'Get student grades',
			'description' => 'A student\'s grades: each course\'s current grade book grade (percent, letter, missing assignments) for a quarter, and the report card grades posted this school year. For a course\'s assignments, use get_student_course_grades.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [ 'student_id' => $student, 'marking_period_id' => $mp ],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentGrades',
		],
		'get_student_course_grades' => [
			'title' => 'Get student course grades',
			'description' => 'One course\'s grade book for a student in a quarter: categories with weights and percents, and every assignment with the student\'s score and comment.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'course_period_id' => [ 'type' => 'integer', 'description' => 'The course\'s section (course_period_id), from get_student_grades or get_student_profile.' ],
				'marking_period_id' => $mp,
			],
			'required' => [ 'student_id', 'course_period_id' ],
			'callback' => 'TeacherMcpToolStudentCourseGrades',
		],
		'get_student_graduation' => [
			'title' => 'Get student graduation audit',
			'description' => 'A student\'s graduation audit against their graduation plan (or another plan, as a what-if): each requirement and subrequirement with credits required, earned and in progress (this year\'s classes) and its status (met, in_progress, short; not_yet before the plan\'s final year), the courses counted for it, extra credits, and the overall status (complete, on_track, behind). Status follows the student\'s grade level (pace): before the final year, behind means credits earned and in progress are under what is expected by the end of the year; in the final year, a requirement stays short even if every current class is passed. Credits come from posted report card grades of every year and school, transfer grades included. Lists the school\'s plans too.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'plan_id' => [ 'type' => 'integer', 'description' => 'Audit against this plan instead of the student\'s own (what-if); omit for the student\'s plan.' ],
			],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentGraduation',
		],
		'list_graduation_students' => [
			'title' => 'List graduation status',
			'description' => 'Students enrolled today with their graduation plan and credit summary: credits required, earned and in progress, status (complete, on_track, behind, no_plan; judged by grade level, see get_student_graduation), credits expected by the end of the year (null in the final year), and the requirements not covered even if every current class is passed. Filter by grade level, plan, status or name. Also lists the plans.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [
				'grade_level' => [ 'type' => 'string', 'description' => 'Grade level short name or title, for example "12".' ],
				'plan_id' => [ 'type' => 'integer', 'description' => 'Only students on this plan; -1 for students with no plan.' ],
				'status' => [ 'type' => 'string', 'enum' => [ 'complete', 'on_track', 'behind', 'no_plan' ], 'description' => 'Only students with this status.' ],
				'query' => [ 'type' => 'string', 'description' => 'Name words or student ID.' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolGraduationStudents',
		],
	];
}

/**
 * Needs Grades > Student Grades
 *
 * @throws TeacherMcpToolError
 */
function _teacherMcpStudentGradesAllowed()
{
	if ( ! AllowUse( 'Grades/StudentGrades.php' ) )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner is not allowed to view Grades > Student Grades in RosarioSIS.' );
	}
}

/**
 * Drop what only makes sense in Next (photo paths, links to the classic pages)
 *
 * @param array $data Next payload.
 *
 * @return array
 */
function _teacherMcpStudentClean( $data )
{
	foreach ( [ 'photo', 'classicUrl', 'canGrades' ] as $key )
	{
		unset( $data[ $key ] );
	}

	return $data;
}

/**
 * search_students
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolSearchStudents( $args )
{
	$result = NextAdminStudentSearch(
		isset( $args['query'] ) ? (string) $args['query'] : '',
		_teacherMcpGradeLevelId( $args ),
		! empty( $args['include_inactive'] )
	);

	$result['students'] = array_map( '_teacherMcpStudentClean', $result['students'] );

	return $result;
}

/**
 * get_student_profile
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentProfile( $args )
{
	return _teacherMcpStudentClean( NextAdminStudent( TeacherMcpArgInt( $args, 'student_id', true ) ) );
}

/**
 * get_student_grades
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentGrades( $args )
{
	_teacherMcpStudentGradesAllowed();

	return NextAdminStudentGrades(
		TeacherMcpArgInt( $args, 'student_id', true ),
		TeacherMcpArgInt( $args, 'marking_period_id' )
	);
}

/**
 * get_student_course_grades
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentCourseGrades( $args )
{
	_teacherMcpStudentGradesAllowed();

	return NextAdminStudentCourse(
		TeacherMcpArgInt( $args, 'student_id', true ),
		TeacherMcpArgInt( $args, 'course_period_id', true ),
		TeacherMcpArgInt( $args, 'marking_period_id' )
	);
}

/**
 * Grade level ID from its short name or title
 *
 * @param array $args Arguments (grade_level).
 *
 * @return int 0 when not given.
 *
 * @throws TeacherMcpToolError
 */
function _teacherMcpGradeLevelId( $args )
{
	$grade_level = isset( $args['grade_level'] ) ? trim( (string) $args['grade_level'] ) : '';

	if ( $grade_level === '' )
	{
		return 0;
	}

	$grade_id = (int) DBGetOne( "SELECT ID FROM school_gradelevels
		WHERE SCHOOL_ID='" . UserSchool() . "'
		AND (LOWER(SHORT_NAME)=LOWER('" . DBEscapeString( $grade_level ) . "')
			OR LOWER(TITLE)=LOWER('" . DBEscapeString( $grade_level ) . "'))
		LIMIT 1" );

	if ( ! $grade_id )
	{
		throw new TeacherMcpToolError( 'Unknown grade_level "' . $grade_level . '" (search_students without it lists the grade levels).' );
	}

	return $grade_id;
}

/**
 * get_student_graduation
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentGraduation( $args )
{
	$audit = NextGradAudit(
		TeacherMcpArgInt( $args, 'student_id', true ),
		TeacherMcpArgInt( $args, 'plan_id' )
	);

	unset( $audit['canAssign'], $audit['canSetup'] );

	if ( ! $audit['plan'] )
	{
		$audit['note'] = 'The student has no graduation plan: pass plan_id for a what-if audit, or an administrator assigns one on Next\'s Graduation page.';
	}

	return $audit;
}

/**
 * list_graduation_students
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolGraduationStudents( $args )
{
	$result = NextGradStudents(
		_teacherMcpGradeLevelId( $args ),
		TeacherMcpArgInt( $args, 'plan_id' ),
		isset( $args['query'] ) ? (string) $args['query'] : ''
	);

	$status = isset( $args['status'] ) ? (string) $args['status'] : '';

	$students = [];

	foreach ( $result['students'] as $student )
	{
		if ( $status !== '' && $student['status'] !== $status )
		{
			continue;
		}

		$students[] = [
			'student_id' => $student['studentId'],
			'name' => $student['lastName'] . ', ' . $student['firstName'],
			'grade_level' => $student['grade'],
			'plan_id' => $student['planId'],
			'required' => $student['required'],
			'earned' => $student['earned'],
			'in_progress' => $student['inProgress'],
			'status' => $student['status'],
			'expected_by_end_of_year' => $student['pace'] ? $student['pace']['expected'] : null,
			'final_year' => $student['pace'] ? $student['pace']['final'] : null,
			'short' => $student['short'],
		];
	}

	$counts = array_count_values( array_column( $result['students'], 'status' ) );

	return [
		'plans' => $result['plans'],
		'count' => count( $students ),
		'status_counts' => $counts,
		'students' => array_slice( $students, 0, 500 ),
		'more' => count( $students ) > 500,
	];
}
