<?php
/**
 * MCP protocol (JSON-RPC 2.0), stateless
 *
 * @link https://modelcontextprotocol.io/specification/2025-11-25/basic/transports#streamable-http
 *
 * @package Teacher MCP plugin
 */

/**
 * Supported MCP protocol versions, latest first
 *
 * @return array
 */
function TeacherMcpProtocolVersions()
{
	return [ '2025-11-25', '2025-06-18', '2025-03-26' ];
}

/**
 * JSON-RPC error response
 *
 * @param mixed  $id      Request ID.
 * @param int    $code    Error code.
 * @param string $message Message.
 *
 * @return array
 */
function TeacherMcpRpcError( $id, $code, $message )
{
	return [
		'jsonrpc' => '2.0',
		'id' => $id,
		'error' => [ 'code' => $code, 'message' => $message ],
	];
}

/**
 * JSON-RPC result response
 *
 * @param mixed $id     Request ID.
 * @param array $result Result.
 *
 * @return array
 */
function TeacherMcpRpcResult( $id, $result )
{
	return [
		'jsonrpc' => '2.0',
		'id' => $id,
		'result' => $result ? $result : new stdClass,
	];
}

/**
 * Handle a JSON-RPC message
 *
 * @param mixed $message   Decoded message.
 * @param array $connector Connector.
 *
 * @return array|null Response, null for notifications (HTTP 202).
 */
function TeacherMcpHandleMessage( $message, $connector )
{
	if ( ! is_array( $message ) || isset( $message[0] ) || $message === [] )
	{
		return TeacherMcpRpcError( null, -32600, 'Invalid Request: expected a single JSON-RPC object.' );
	}

	$id = array_key_exists( 'id', $message ) ? $message['id'] : null;

	if ( ! isset( $message['method'] ) )
	{
		return array_key_exists( 'result', $message ) || array_key_exists( 'error', $message ) ?
			null :
			TeacherMcpRpcError( $id, -32600, 'Invalid Request: missing method.' );
	}

	if ( issetVal( $message['jsonrpc'] ) !== '2.0' || ! is_string( $message['method'] ) )
	{
		return TeacherMcpRpcError( $id, -32600, 'Invalid Request.' );
	}

	if ( ! array_key_exists( 'id', $message ) )
	{
		// Notification.
		return null;
	}

	$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : [];

	switch ( $message['method'] )
	{
		case 'initialize':

			return TeacherMcpRpcResult( $id, TeacherMcpInitialize( $params, $connector ) );

		case 'ping':

			return TeacherMcpRpcResult( $id, [] );

		case 'tools/list':

			return TeacherMcpRpcResult( $id, [ 'tools' => TeacherMcpToolsList( $connector ) ] );

		case 'tools/call':

			return TeacherMcpToolsCall( $id, $params, $connector );
	}

	return TeacherMcpRpcError( $id, -32601, 'Method not found: ' . $message['method'] );
}

/**
 * initialize
 *
 * @param array $params    Params.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpInitialize( $params, $connector )
{
	$versions = TeacherMcpProtocolVersions();

	$version = isset( $params['protocolVersion'] ) && in_array( $params['protocolVersion'], $versions, true ) ?
		$params['protocolVersion'] : $versions[0];

	$teachers = TeacherMcpConnectorTeachers( $connector );

	$can = [];

	if ( $connector['CAN_ATTENDANCE'] === 'Y' )
	{
		$can[] = 'take attendance';
	}

	if ( $connector['CAN_GRADES'] === 'Y' )
	{
		$can[] = 'enter grades, manage assignments and categories, and post final grades';
	}

	return [
		'protocolVersion' => $version,
		'capabilities' => [ 'tools' => [ 'listChanged' => false ] ],
		'serverInfo' => [
			'name' => 'rosariosis-teacher',
			'title' => 'RosarioSIS (' . $connector['TITLE'] . ')',
			'version' => TEACHER_MCP_VERSION,
		],
		'instructions' => 'RosarioSIS student information system. You act as ' .
			( count( $teachers ) === 1 ? 'the teacher ' . reset( $teachers ) :
				count( $teachers ) . ' teachers (' . implode( ', ', $teachers ) . '); pass teacher_id to every tool, see list_teachers' ) .
			', with their RosarioSIS permissions. You can view sections, rosters, students, attendance, grade books and final grades' .
			( $can ? ', and ' . implode( ', ', $can ) : ' (read-only)' ) . '. ' .
			'Start with get_teaching_center or list_sections to find section (course_period_id) IDs. ' .
			'Read before writing (get_attendance for code IDs, get_gradebook for assignment IDs) and tell the user what you changed. ' .
			'Dates use the school\'s calendar date ("today" may differ from the real date). ' .
			'Student data is confidential: share it only with people entitled to it.',
	];
}

/**
 * tools/list
 *
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolsList( $connector )
{
	$several = count( TeacherMcpConnectorTeachers( $connector ) ) > 1;

	$list = [];

	foreach ( TeacherMcpConnectorTools( $connector ) as $name => $tool )
	{
		$properties = $tool['properties'];

		$required = $tool['required'];

		if ( ! isset( $tool['teacher'] ) || $tool['teacher'] !== false )
		{
			$properties = [ 'teacher_id' => [
				'type' => 'integer',
				'description' => $several ? 'Teacher to act as, from list_teachers.' : 'Optional: the only teacher of this connection.',
			] ] + $properties;

			if ( $several )
			{
				array_unshift( $required, 'teacher_id' );
			}
		}

		$list[] = [
			'name' => $name,
			'title' => $tool['title'],
			'description' => $tool['description'],
			'inputSchema' => [
				'type' => 'object',
				'properties' => $properties ? $properties : new stdClass,
				'required' => $required,
				'additionalProperties' => false,
			],
			'annotations' => [
				'title' => $tool['title'],
				'readOnlyHint' => empty( $tool['write'] ),
				'destructiveHint' => ! empty( $tool['destructive'] ),
				'idempotentHint' => empty( $tool['write'] ),
				'openWorldHint' => false,
			],
		];
	}

	return $list;
}

/**
 * Act as a teacher of the connector for the rest of the request
 *
 * One tool call per request: RosarioSIS caches the user (User(), AllowUse())
 * for the request, so the teacher is set once, before anything reads it.
 *
 * @param array $args      Tool arguments (teacher_id).
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 */
function TeacherMcpActAs( $args, $connector )
{
	global $_ROSARIO;

	$teachers = TeacherMcpConnectorTeachers( $connector );

	$teacher_id = TeacherMcpArgInt( $args, 'teacher_id' );

	if ( ! $teacher_id && count( $teachers ) === 1 )
	{
		$teacher_id = key( $teachers );
	}

	if ( ! $teacher_id || ! isset( $teachers[ $teacher_id ] ) )
	{
		$list = [];

		foreach ( $teachers as $staff_id => $name )
		{
			$list[] = $staff_id . ' (' . $name . ')';
		}

		throw new TeacherMcpToolError( ( $teacher_id ? 'This connection does not act for teacher ' . $teacher_id . '. ' : 'teacher_id is required. ' ) .
			'Teachers: ' . ( $list ? implode( ', ', $list ) : 'none' ) . '.' );
	}

	$_SESSION['STAFF_ID'] = $teacher_id;

	unset( $_ROSARIO['User'] );

	if ( User( 'PROFILE' ) !== 'teacher' )
	{
		throw new TeacherMcpToolError( 'This user is not a teacher.' );
	}

	NextApiEnsureContext();

	if ( ! UserSchool() )
	{
		throw new TeacherMcpToolError( 'This teacher has no school this school year.' );
	}
}

/**
 * Error from the Next functions, in words
 *
 * @param NextApiError $e Error.
 *
 * @return string
 */
function TeacherMcpNextErrorText( NextApiError $e )
{
	$messages = [
		'section_not_found' => 'Section not found among this teacher\'s sections this school year (check course_period_id and teacher_id).',
		'student_not_found' => 'Student not found among this teacher\'s students.',
		'assignment_not_found' => 'Assignment not found in this section and quarter (check assignment_id and marking_period_id).',
		'type_not_found' => 'Category not found among this teacher\'s categories for the course.',
		'type_has_assignments' => 'This category still has assignments: move or delete them first.',
		'not_allowed' => 'The teacher\'s RosarioSIS profile is not allowed to do this.',
		'not_editable' => 'This can no longer be edited (outside the edit or grade posting window set in RosarioSIS).',
		'cannot_take' => 'Attendance cannot be taken for this section on this date.',
		'no_gradebook' => 'This section has no grade book (no grade scale).',
		'no_marking_period' => 'No quarter found for this date.',
		'bad_marking_period' => 'Unknown marking_period_id for this section.',
		'student_not_in_section' => 'A student is not in this section.',
		'bad_code' => 'Unknown attendance code_id for this section (see get_attendance).',
		'bad_assignment' => 'Unknown assignment_id for this section and quarter.',
		'bad_points' => 'Points not understood: use a number, "*", a percent like "85%", a letter grade, or "".',
		'bad_grade' => 'Unknown grade_id (see the grade scale in get_final_grades).',
		'bad_percent' => 'percent must be a number from 0 to 100 or more.',
		'no_grade_for_percent' => 'No grade of the scale matches this percent.',
		'config_admin_override' => 'Administrators set the grade book configuration: the teacher cannot change it.',
		'bad_date' => 'Bad date: use YYYY-MM-DD.',
	];

	$code = (string) issetVal( $e->body['error'], 'error' );

	$details = $e->body;

	unset( $details['error'] );

	return ( isset( $messages[ $code ] ) ? $messages[ $code ] : 'Error: ' . $code ) .
		( $details ? ' ' . json_encode( $details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '' );
}

/**
 * tools/call
 *
 * @param mixed $id        Request ID.
 * @param array $params    name, arguments.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolsCall( $id, $params, $connector )
{
	global $next_api_throw;

	$name = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';

	$tools = TeacherMcpConnectorTools( $connector );

	if ( ! isset( $tools[ $name ] ) )
	{
		$all = TeacherMcpTools();

		return isset( $all[ $name ] ) ?
			TeacherMcpRpcResult( $id, [
				'content' => [ [ 'type' => 'text', 'text' => 'This connection is not allowed to ' .
					( $all[ $name ]['write'] === 'attendance' ? 'take attendance' : 'change grades' ) .
					'. The connector\'s owner can allow it on the Claude connectors page in Next.' ] ],
				'isError' => true,
			] ) :
			TeacherMcpRpcError( $id, -32602, 'Unknown tool: ' . $name );
	}

	$tool = $tools[ $name ];

	$args = isset( $params['arguments'] ) ? $params['arguments'] : [];

	if ( ! is_array( $args ) )
	{
		return TeacherMcpRpcError( $id, -32602, 'Tool arguments must be an object.' );
	}

	$next_api_throw = true;

	try
	{
		if ( ! isset( $tool['teacher'] ) || $tool['teacher'] !== false )
		{
			TeacherMcpActAs( $args, $connector );
		}

		unset( $args['teacher_id'] );

		// Audit log: what Claude did, as whom. Goes to the PHP error log (docker logs).
		error_log( 'Teacher_MCP: connector ' . (int) $connector['ID'] .
			( isset( $_SESSION['STAFF_ID'] ) ? ' as staff ' . (int) $_SESSION['STAFF_ID'] : '' ) . ' ' .
			$name . ' ' . mb_substr( json_encode( $args ), 0, 300 ) );

		$data = call_user_func( $tool['callback'], $args, $connector );

		$text = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

		$is_error = false;
	}
	catch ( TeacherMcpToolError $e )
	{
		$text = $e->getMessage();

		$is_error = true;
	}
	catch ( NextApiError $e )
	{
		$text = TeacherMcpNextErrorText( $e );

		$is_error = true;
	}

	return TeacherMcpRpcResult( $id, [
		'content' => [ [ 'type' => 'text', 'text' => $text ] ],
		'isError' => $is_error,
	] );
}
