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
			'description' => 'Find students of the school this school year (any student, not only a teacher\'s). Every word must match the first, middle or last name, the username, or the student ID. Can also filter on the school\'s student fields (custom fields, see list_student_fields) and return their values. Returns at most 200, with the total; also lists the grade levels.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [
				'query' => [ 'type' => 'string', 'description' => 'Name words, username or student ID; empty for everyone.' ],
				'grade_level' => [ 'type' => 'string', 'description' => 'Grade level short name or title, for example "10".' ],
				'include_inactive' => [ 'type' => 'boolean', 'description' => 'Also students not enrolled today (dropped, or not started yet).' ],
				'field_filters' => [
					'type' => 'array',
					'description' => 'Student field conditions, all of which must hold (at most 10).',
					'items' => [
						'type' => 'object',
						'properties' => [
							'field' => [ 'type' => 'string', 'description' => 'Field ID or title, from list_student_fields.' ],
							'match' => [ 'type' => 'string', 'enum' => [ 'equals', 'contains', 'empty', 'not_empty', 'less_than', 'greater_than' ], 'description' => 'equals (default; case ignored; an option\'s label or code; checkbox: yes or no; multiple: has that option), contains (text), empty, not_empty, less_than and greater_than (numbers, dates YYYY-MM-DD).' ],
							'value' => [ 'type' => 'string', 'description' => 'Value to compare; not for empty and not_empty.' ],
						],
						'required' => [ 'field' ],
					],
				],
				'fields' => [
					'type' => 'array',
					'items' => [ 'type' => 'string' ],
					'description' => 'Student fields (IDs or titles) whose values to return for each student, in "fields" (at most 30).',
				],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolSearchStudents',
		],
		'list_student_fields' => [
			'title' => 'List student fields',
			'description' => 'The school\'s student fields (Students > Student Fields: General Info, Medical and the school\'s own custom fields) that the connector\'s owner may see, by category: ID, title, type and the options of select fields. Also the Address Fields and Contact Fields, whose values get_student_profile shows on each address and contact. Use the IDs or titles with search_students.',
			'teacher' => false,
			'owner' => 'students',
			'write' => null,
			'properties' => [],
			'required' => [],
			'callback' => 'TeacherMcpToolStudentFields',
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
			'description' => 'A student\'s graduation audit against their graduation plan (or another plan, as a what-if): each requirement and subrequirement with credits required, earned and in progress (this year\'s classes and requested courses not scheduled yet) and its status (met, in_progress, short; not_yet before the plan\'s final year), the courses counted for it, extra credits, and the overall status (complete, on_track, behind). Status follows the student\'s grade level (pace): before the final year, behind means credits earned and in progress are under what is expected by the end of the year; in the final year, a requirement stays short even if every current and requested class is passed. Credits come from posted report card grades of every year and school, transfer grades included. Lists the school\'s plans too.',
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
			'description' => 'Students enrolled today with their graduation plan and credit summary: credits required, earned and in progress, status (complete, on_track, behind, no_plan; judged by grade level, see get_student_graduation), credits expected by the end of the year (null in the final year), and the requirements not covered even if every current and requested class is passed. Filter by grade level, plan, status or name. Also lists the plans.',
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
	$fields = _teacherMcpStudentFieldList();

	$extra = [ 'where' => '', 'columns' => [] ];

	$filters = isset( $args['field_filters'] ) ? $args['field_filters'] : [];

	if ( ! is_array( $filters ) || count( $filters ) > 10 )
	{
		throw new TeacherMcpToolError( 'field_filters must be an array of at most 10 conditions.' );
	}

	foreach ( $filters as $filter )
	{
		if ( ! is_array( $filter ) || ! isset( $filter['field'] ) )
		{
			throw new TeacherMcpToolError( 'Each field filter needs a field.' );
		}

		$extra['where'] .= ' AND ' . _teacherMcpFieldCondition(
			_teacherMcpStudentField( $fields, $filter['field'] ),
			isset( $filter['match'] ) ? (string) $filter['match'] : 'equals',
			isset( $filter['value'] ) ? $filter['value'] : null
		);
	}

	$wanted = isset( $args['fields'] ) ? $args['fields'] : [];

	if ( ! is_array( $wanted ) || count( $wanted ) > 30 )
	{
		throw new TeacherMcpToolError( 'fields must be an array of at most 30 field IDs or titles.' );
	}

	$returned = [];

	foreach ( $wanted as $name )
	{
		$field = _teacherMcpStudentField( $fields, $name );

		$returned[ (int) $field['ID'] ] = $field;

		$extra['columns'][] = 'CUSTOM_' . (int) $field['ID'];
	}

	$result = NextAdminStudentSearch(
		isset( $args['query'] ) ? (string) $args['query'] : '',
		_teacherMcpGradeLevelId( $args ),
		! empty( $args['include_inactive'] ),
		$extra
	);

	$result['students'] = array_map( function( $student ) use ( $returned )
	{
		if ( $returned )
		{
			$values = [];

			foreach ( $returned as $id => $field )
			{
				$title = ParseMLField( $field['TITLE'] );

				$values[ isset( $values[ $title ] ) ? $title . ' (' . $id . ')' : $title ] =
					_nextAdminFieldValue( $field, $student['custom'][ 'CUSTOM_' . $id ] );
			}

			$student['fields'] = $values;
		}

		unset( $student['custom'] );

		return _teacherMcpStudentClean( $student );
	}, $result['students'] );

	return $result;
}

/**
 * Student fields the connector's owner may see (as in Student Info), by ID
 *
 * @return array [ ID => custom_fields row with CATEGORY_TITLE ]
 */
function _teacherMcpStudentFieldList()
{
	$fields_RET = DBGet( "SELECT cf.ID,cf.TYPE,cf.TITLE,cf.SELECT_OPTIONS,cf.CATEGORY_ID,cf.REQUIRED,
		sfc.TITLE AS CATEGORY_TITLE
		FROM custom_fields cf
		JOIN student_field_categories sfc ON sfc.ID=cf.CATEGORY_ID
		ORDER BY sfc.SORT_ORDER IS NULL,sfc.SORT_ORDER,sfc.ID,cf.SORT_ORDER IS NULL,cf.SORT_ORDER,cf.TITLE" );

	$fields = [];

	foreach ( (array) $fields_RET as $field )
	{
		if ( AllowUse( 'Students/Student.php&category_id=' . (int) $field['CATEGORY_ID'] ) )
		{
			$fields[ (int) $field['ID'] ] = $field;
		}
	}

	return $fields;
}

/**
 * A student field by ID or title (case ignored)
 *
 * @param array  $fields _teacherMcpStudentFieldList()
 * @param string $name   ID or title.
 *
 * @return array Field row.
 */
function _teacherMcpStudentField( $fields, $name )
{
	$name = trim( (string) $name );

	if ( ctype_digit( $name ) && isset( $fields[ (int) $name ] ) )
	{
		return $fields[ (int) $name ];
	}

	foreach ( $fields as $field )
	{
		if ( mb_strtolower( ParseMLField( $field['TITLE'] ) ) === mb_strtolower( $name ) )
		{
			return $field;
		}
	}

	throw new TeacherMcpToolError( 'Unknown student field "' . $name . '" (list_student_fields lists those you may see).' );
}

/**
 * Options of a select field: [ code => label ]
 *
 * @param array $field Field row.
 *
 * @return array
 */
function _teacherMcpFieldOptions( $field )
{
	$options = [];

	foreach ( preg_split( '/\r\n|\r|\n/', (string) $field['SELECT_OPTIONS'] ) as $option )
	{
		$option = trim( $option );

		if ( $option === '' )
		{
			continue;
		}

		$pipe = mb_strpos( $option, '|' );

		if ( $pipe !== false && in_array( $field['TYPE'], [ 'exports', 'select', 'autos' ], true ) )
		{
			$options[ mb_substr( $option, 0, $pipe ) ] = mb_substr( $option, $pipe + 1 );
		}
		else
		{
			$options[ $option ] = $option;
		}
	}

	return $options;
}

/**
 * SQL condition on a student field (students s)
 *
 * @param array  $field Field row.
 * @param string $match equals, contains, empty, not_empty, less_than, greater_than.
 * @param mixed  $value Value.
 *
 * @return string
 */
function _teacherMcpFieldCondition( $field, $match, $value )
{
	$column = 's.CUSTOM_' . (int) $field['ID'];

	$title = ParseMLField( $field['TITLE'] );

	// No '' literal: RosarioSIS's DBQuery() turns ='' into NULL.
	$text = "CAST(" . $column . " AS TEXT)";

	if ( $match === 'empty' )
	{
		return "(" . $column . " IS NULL OR LENGTH(" . $text . ")=0)";
	}

	if ( $match === 'not_empty' )
	{
		return "LENGTH(" . $text . ")>0";
	}

	if ( $value === null || ( ! is_scalar( $value ) ) || trim( (string) $value ) === '' )
	{
		throw new TeacherMcpToolError( 'The filter on "' . $title . '" needs a value.' );
	}

	$value = trim( (string) $value );

	switch ( $match )
	{
		case 'equals':

			if ( $field['TYPE'] === 'radio' )
			{
				$yes = in_array( mb_strtolower( $value ), [ 'y', 'yes', 'true', '1', 'checked' ], true );

				return $yes ? $column . "='Y'" : "(" . $column . " IS NULL OR " . $column . "<>'Y')";
			}

			if ( in_array( $field['TYPE'], [ 'select', 'autos', 'exports', 'multiple' ], true ) )
			{
				// Label or code of an option, else the value as typed (autos may hold others).
				foreach ( _teacherMcpFieldOptions( $field ) as $code => $label )
				{
					if ( mb_strtolower( $label ) === mb_strtolower( $value ) || mb_strtolower( $code ) === mb_strtolower( $value ) )
					{
						$value = (string) $code;

						break;
					}
				}

				if ( $field['TYPE'] === 'multiple' )
				{
					// Stored as ||one||two||.
					return "LOWER(" . $text . ") LIKE '%||" . DBEscapeString( addcslashes( mb_strtolower( $value ), '\\%_' ) ) . "||%'";
				}
			}

			if ( $field['TYPE'] === 'date' )
			{
				return $column . "='" . _teacherMcpFieldDate( $title, $value ) . "'";
			}

			if ( $field['TYPE'] === 'numeric' )
			{
				return $column . "=" . _teacherMcpFieldNumber( $title, $value );
			}

			return "LOWER(" . $text . ")=LOWER('" . DBEscapeString( $value ) . "')";

		case 'contains':

			return "LOWER(" . $text . ") LIKE '%" . DBEscapeString( addcslashes( mb_strtolower( $value ), '\\%_' ) ) . "%'";

		case 'less_than':
		case 'greater_than':

			$operator = $match === 'less_than' ? '<' : '>';

			if ( $field['TYPE'] === 'date' )
			{
				return $column . $operator . "'" . _teacherMcpFieldDate( $title, $value ) . "'";
			}

			if ( $field['TYPE'] === 'numeric' )
			{
				return $column . $operator . _teacherMcpFieldNumber( $title, $value );
			}

			throw new TeacherMcpToolError( '"' . $title . '" is not a number or date field: use equals or contains.' );
	}

	throw new TeacherMcpToolError( 'Unknown match "' . $match . '".' );
}

/**
 * @param string $title Field title.
 * @param string $value Value.
 *
 * @return string YYYY-MM-DD
 */
function _teacherMcpFieldDate( $title, $value )
{
	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) || ! checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) ) )
	{
		throw new TeacherMcpToolError( '"' . $title . '" is a date: use YYYY-MM-DD.' );
	}

	return $value;
}

/**
 * @param string $title Field title.
 * @param string $value Value.
 *
 * @return string Number.
 */
function _teacherMcpFieldNumber( $title, $value )
{
	if ( ! is_numeric( $value ) )
	{
		throw new TeacherMcpToolError( '"' . $title . '" is a number.' );
	}

	return (string) (float) $value;
}

/**
 * list_student_fields
 *
 * @return array { categories, addressFields, contactFields }
 */
function TeacherMcpToolStudentFields()
{
	NextAdminStudentsAllowed();

	$describe = function( $field )
	{
		$described = [
			'id' => (int) $field['ID'],
			'title' => ParseMLField( $field['TITLE'] ),
			'type' => $field['TYPE'],
		];

		if ( in_array( $field['TYPE'], [ 'select', 'autos', 'exports', 'multiple' ], true ) )
		{
			$options = _teacherMcpFieldOptions( $field );

			// Codes only where they differ from the labels.
			$described['options'] = array_values( array_map( function( $code, $label )
			{
				return (string) $code === (string) $label ? $label : [ 'code' => (string) $code, 'label' => $label ];
			}, array_keys( $options ), $options ) );
		}

		if ( ! empty( $field['REQUIRED'] ) )
		{
			$described['required'] = true;
		}

		return $described;
	};

	$categories = [];

	foreach ( _teacherMcpStudentFieldList() as $field )
	{
		$category_id = (int) $field['CATEGORY_ID'];

		if ( ! isset( $categories[ $category_id ] ) )
		{
			$categories[ $category_id ] = [
				'id' => $category_id,
				'title' => ParseMLField( $field['CATEGORY_TITLE'] ),
				'fields' => [],
			];
		}

		$categories[ $category_id ]['fields'][] = $describe( $field );
	}

	$result = [ 'categories' => array_values( $categories ) ];

	// Address and contact fields: shown with Addresses & Contacts (category 3).
	if ( AllowUse( 'Students/Student.php&category_id=3' ) )
	{
		foreach ( [ 'addressFields' => 'address', 'contactFields' => 'people' ] as $key => $table )
		{
			$result[ $key ] = array_values( array_map( function( $field ) use ( $describe )
			{
				return $describe( $field ) + [ 'category' => ParseMLField( (string) $field['CATEGORY_TITLE'] ) ];
			}, (array) DBGet( "SELECT f.ID,f.TYPE,f.TITLE,f.SELECT_OPTIONS,f.REQUIRED,c.TITLE AS CATEGORY_TITLE
				FROM " . $table . "_fields f
				LEFT JOIN " . $table . "_field_categories c ON c.ID=f.CATEGORY_ID
				ORDER BY c.SORT_ORDER IS NULL,c.SORT_ORDER,c.ID,f.SORT_ORDER IS NULL,f.SORT_ORDER,f.TITLE" ) ) );
		}
	}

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
