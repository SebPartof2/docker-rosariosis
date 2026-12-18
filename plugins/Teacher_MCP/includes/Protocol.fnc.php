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

	$requests = $connector['CAN_REQUESTS'] === 'Y' ?
		' Course requests (Scheduling > Requests): get_request_options, find_students, get_student_requests, ' .
		'save_student_requests, add_course_requests and remove_course_requests run as the administrator who made this connection, ' .
		'with no teacher_id. They work in the current school year, or a later one after Rollover with school_year (2027 for 2027-2028): ' .
		'pass the same school_year to every request tool, course IDs differ between years. Read before changing, and report what you changed.' : '';

	if ( $connector['CAN_STUDENTS'] === 'Y' )
	{
		$requests .= ' Student profiles and grades: search_students, list_student_fields, get_student_profile, get_student_grades and ' .
			'get_student_course_grades, get_student_graduation and list_graduation_students cover every student of the school (not only a teacher\'s), ' .
			'run as the administrator who made this connection, with no teacher_id. ' .
			'The school\'s custom student fields: list_student_fields, then search_students with field_filters and fields.';
	}

	if ( $connector['CAN_OFFICE_ATTENDANCE'] === 'Y' )
	{
		$requests .= ' Office absences (Attendance > Add Absences): get_office_attendance_options, find_attendance_students, ' .
			'get_student_attendance and add_office_absences cover every student of the school, run as the administrator who ' .
			'made this connection, with no teacher_id. An office code overrides the teacher\'s for those periods. ' .
			'Confirm the students, dates, periods and code with the user before adding, and report what you changed.';
	}

	$requests .= ' Staff departments and their leads: list_departments (read only, no teacher_id).';

	if ( isset( $connector['CAN_MESSAGES'] ) && $connector['CAN_MESSAGES'] === 'Y' && $teachers )
	{
		$requests .= ' Internal staff messages (Next > Messages), as the teacher (teacher_id): list_messages, read_message_thread, ' .
			'list_message_recipients, send_message, reply_message and archive_message_thread. Messages are private: ' .
			'share them only with the teacher. Confirm recipients and text with the user before sending, and report what you sent.';
	}

	$owner = TeacherMcpOwner( $connector );

	if ( $owner && $owner['PROFILE'] === 'admin' )
	{
		$requests .= ' Student message accounts (Next > Messages): a few trusted students have messages, used only through you. ' .
			'list_student_message_accounts lists them (student_id); list_student_messages, read_student_message_thread, ' .
			'list_student_message_recipients, send_student_message, reply_student_message and archive_student_message_thread ' .
			'act as one of them (student_id, no teacher_id). add_student_message_account and remove_student_message_account ' .
			'only when the user asks. Confirm recipients and text with the user before sending, and report what you sent.';
	}

	if ( $teachers && count( $teachers ) > 1 )
	{
		$requests .= ' Many teachers at once (one call instead of one per section or teacher): get_day_status (every section of a date: ' .
			'attendance taken, absences, office codes, assignments due and graded)' .
			( $connector['CAN_ATTENDANCE'] === 'Y' || $connector['CAN_GRADES'] === 'Y' ? ', save_sections (attendance and grades of many sections, ' .
				'each as its teacher, all or nothing; attendance as default_code_id plus exceptions, grades as scores by student ID)' : '' ) .
			( isset( $connector['CAN_MESSAGES'] ) && $connector['CAN_MESSAGES'] === 'Y' ? ', list_unread_all and mark_messages_read' : '' ) .
			' and list_intervention_updates (log entries since a time). Write tools take an optional request_id: ' .
			'retrying with the same request_id returns the first call\'s result instead of saving twice.';
	}

	if ( $teachers )
	{
		$requests .= ' Student interventions (Next > Interventions), as the teacher (teacher_id), only those whose team the teacher is on: ' .
			'list_interventions, get_intervention, add_intervention_note (notes cannot be edited: confirm the text first) and ' .
			'add_intervention_accommodation (case manager and intervenists only).';
	}

	return [
		'protocolVersion' => $version,
		'capabilities' => [ 'tools' => [ 'listChanged' => false ] ],
		'serverInfo' => [
			'name' => 'rosariosis-teacher',
			'title' => 'RosarioSIS (' . $connector['TITLE'] . ')',
			'version' => TEACHER_MCP_VERSION,
		],
		'instructions' => 'RosarioSIS student information system. ' . ( ! $teachers ? 'This connection has no teacher.' . $requests : 'You act as ' .
			( count( $teachers ) === 1 ? 'the teacher ' . reset( $teachers ) :
				count( $teachers ) . ' teachers (' . implode( ', ', $teachers ) . '); pass teacher_id to every tool, see list_teachers' ) .
			', with their RosarioSIS permissions. You can view sections, rosters, students, attendance, grade books and final grades' .
			( $can ? ', and ' . implode( ', ', $can ) : ' (read-only)' ) . '. ' .
			'Start with get_teaching_center or list_sections to find section (course_period_id) IDs. ' .
			'Read before writing (get_attendance for code IDs, get_gradebook for assignment IDs) and tell the user what you changed. ' .
			'Dates use the school\'s calendar date ("today" may differ from the real date). ' .
			'Student data is confidential: share it only with people entitled to it.' . $requests ),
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

		if ( ! empty( $tool['write'] ) )
		{
			$properties['request_id'] = [
				'type' => 'string',
				'description' => 'Optional: your own unique ID for this call (e.g. a UUID), up to 100 characters. ' .
					'Retrying with the same request_id returns the first call\'s result instead of saving again.',
			];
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
 * @param NextApiError $e     Error.
 * @param bool         $owner Tool run as the connector's owner.
 *
 * @return string
 */
function TeacherMcpNextErrorText( NextApiError $e, $owner = false, $student = false )
{
	$messages = $student ? [
		'thread_not_found' => 'Conversation not found among this student\'s messages (see list_student_messages).',
		'account_not_found' => 'This student has no messages account (see list_student_message_accounts).',
		'bad_account' => 'Unknown account_ids: not a student message account (see list_student_message_recipients).',
		'no_recipients' => 'No one to send to: give staff_ids, department_ids or account_ids (see list_student_message_recipients). A student cannot write only to themselves.',
		'student_not_found' => 'Student not found: not enrolled in the school this school year.',
		'not_allowed' => 'The connector\'s owner is not allowed to view Students > Student Info in RosarioSIS.',
	] : [];

	$messages += $owner ? [
		'student_not_found' => 'Student not found: not enrolled in the school this school year (see search_students).',
		'section_not_found' => 'Section not found among the student\'s courses this school year (see get_student_grades).',
		'plan_not_found' => 'Graduation plan not found in this school (get_student_graduation and list_graduation_students list the plans).',
		'not_allowed' => 'The connector\'s owner is not allowed to do this in RosarioSIS (profile permissions).',
	] : [];

	$messages += [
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
		'thread_not_found' => 'Conversation not found among this teacher\'s messages (see list_messages).',
		'body_required' => 'The text is empty.',
		'body_too_long' => 'The text is too long (messages and notes: 10,000 characters; accommodations: 500).',
		'subject_required' => 'A new conversation needs a subject.',
		'no_recipients' => 'No one to send to: give staff_ids or department_ids with members (see list_message_recipients). The teacher cannot write only to themselves.',
		'bad_recipient' => 'Unknown staff_id: not a teacher or administrator of the school this school year (see list_message_recipients).',
		'bad_department' => 'Unknown department_id (see list_message_recipients).',
		'too_many_recipients' => 'More than 500 recipients.',
		'intervention_not_found' => 'Intervention not found among this teacher\'s interventions (see list_interventions).',
		'intervention_closed' => 'This intervention is closed: it is read-only.',
		'accommodations_not_allowed' => 'Only the intervention\'s case manager and intervenists can add accommodations.',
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

		$what = [ 'attendance' => 'take attendance', 'grades' => 'change grades', 'requests' => 'edit course requests', 'messages' => 'read or send messages', 'interventions' => 'write in interventions', 'sections' => 'take attendance or change grades' ];

		return isset( $all[ $name ] ) ?
			TeacherMcpRpcResult( $id, [
				'content' => [ [ 'type' => 'text', 'text' => 'This connection is not allowed to ' .
					( ! empty( $all[ $name ]['admin'] ) ? 'use student message accounts (only connectors made by an administrator can)' :
					( ! empty( $all[ $name ]['owner'] ) ? TeacherMcpOwnerPermissions()[ $all[ $name ]['owner'] ]['what'] :
						( ! empty( $all[ $name ]['messages'] ) && ( ! isset( $connector['CAN_MESSAGES'] ) || $connector['CAN_MESSAGES'] !== 'Y' ) ? $what['messages'] :
						( empty( $connector['TEACHER_IDS'] ) ? 'act as a teacher (it has none)' :
							$what[ $all[ $name ]['write'] ] ) ) ) ) .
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

	$request_id = isset( $args['request_id'] ) && is_scalar( $args['request_id'] ) ? mb_substr( trim( (string) $args['request_id'] ), 0, 100 ) : '';

	unset( $args['request_id'] );

	if ( $request_id !== '' && ! empty( $tool['write'] ) )
	{
		// Safe retries: a request_id already used answers with its first result.
		$earlier = TeacherMcpRequestBegin( $connector, $name, $request_id );

		if ( $earlier !== null )
		{
			return TeacherMcpRpcResult( $id, $earlier );
		}
	}
	else
	{
		$request_id = '';
	}

	$next_api_throw = true;

	try
	{
		if ( ! empty( $tool['admin'] ) )
		{
			TeacherMcpActAsAdmin( $connector );
		}
		elseif ( ! empty( $tool['owner'] ) )
		{
			TeacherMcpActAsOwner( $connector, $tool );

			if ( ! empty( $tool['years'] ) )
			{
				// Course requests of a later school year.
				TeacherMcpUseSchoolYear( $args, $tool );

				unset( $args['school_year'] );
			}
		}
		elseif ( ! isset( $tool['teacher'] ) || $tool['teacher'] !== false )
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
		$text = TeacherMcpNextErrorText( $e, ! empty( $tool['owner'] ), ! empty( $tool['admin'] ) );

		$is_error = true;
	}

	// Student message accounts: back to the connector's own identity.
	$GLOBALS['next_msg_student'] = 0;

	if ( $request_id !== '' )
	{
		TeacherMcpRequestEnd( $connector, $request_id, $is_error, $text );
	}

	return TeacherMcpRpcResult( $id, [
		'content' => [ [ 'type' => 'text', 'text' => $text ] ],
		'isError' => $is_error,
	] );
}

/**
 * A write with a request_id: first time, or a retry?
 *
 * @param array  $connector  Connector.
 * @param string $tool       Tool name.
 * @param string $request_id Claude's request ID.
 *
 * @return array|null Tool result to answer with (retry), or null: run the tool.
 */
function TeacherMcpRequestBegin( $connector, $tool, $request_id )
{
	$connector_id = (int) $connector['ID'];

	if ( mt_rand( 1, 50 ) === 1 )
	{
		DBQuery( "DELETE FROM teacher_mcp_requests WHERE CREATED_AT<CURRENT_TIMESTAMP - INTERVAL '7 days'" );
	}

	$insert_sql = "INSERT INTO teacher_mcp_requests (CONNECTOR_ID,REQUEST_ID,TOOL,STATUS)
		VALUES ('" . $connector_id . "','" . DBEscapeString( $request_id ) . "','" . DBEscapeString( $tool ) . "','running')
		ON CONFLICT DO NOTHING
		RETURNING 1";

	if ( DBGetOne( $insert_sql ) )
	{
		return null;
	}

	$row = DBGet( "SELECT TOOL,STATUS,RESULT,
		EXTRACT(EPOCH FROM CURRENT_TIMESTAMP-CREATED_AT) AS AGE
		FROM teacher_mcp_requests
		WHERE CONNECTOR_ID='" . $connector_id . "'
		AND REQUEST_ID='" . DBEscapeString( $request_id ) . "'" );

	$row = $row ? $row[1] : null;

	$error = function( $text )
	{
		return [ 'content' => [ [ 'type' => 'text', 'text' => $text ] ], 'isError' => true ];
	};

	if ( ! $row )
	{
		return $error( 'Could not check request_id. Retry.' );
	}

	if ( $row['TOOL'] !== $tool )
	{
		return $error( 'This request_id was already used for ' . $row['TOOL'] . '. Use a new request_id for a new call.' );
	}

	if ( $row['STATUS'] === 'done' )
	{
		$result = json_decode( (string) $row['RESULT'], true );

		return [
			'content' => [ [ 'type' => 'text', 'text' => json_encode( [
				'duplicate_request_id' => true,
				'note' => 'Already done by an earlier call with this request_id: nothing was saved again. This is that call\'s result.',
				'result' => $result === null ? $row['RESULT'] : $result,
			], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) ] ],
			'isError' => false,
		];
	}

	if ( (float) $row['AGE'] < 300 )
	{
		return $error( 'A call with this request_id is still running. Wait a few seconds, then retry with the same request_id to get its result.' );
	}

	// Started over 5 minutes ago and never finished: it stopped (a failed save_sections saves nothing). Run again.
	DBQuery( "UPDATE teacher_mcp_requests
		SET CREATED_AT=CURRENT_TIMESTAMP
		WHERE CONNECTOR_ID='" . $connector_id . "'
		AND REQUEST_ID='" . DBEscapeString( $request_id ) . "'" );

	return null;
}

/**
 * A write with a request_id is over: keep its result, or forget it after an error (nothing saved,
 * the same request_id may run again)
 *
 * @param array  $connector  Connector.
 * @param string $request_id Claude's request ID.
 * @param bool   $is_error   The tool failed.
 * @param string $text       The tool's result text.
 */
function TeacherMcpRequestEnd( $connector, $request_id, $is_error, $text )
{
	$where = " WHERE CONNECTOR_ID='" . (int) $connector['ID'] . "'
		AND REQUEST_ID='" . DBEscapeString( $request_id ) . "'";

	DBQuery( $is_error ?
		"DELETE FROM teacher_mcp_requests" . $where :
		"UPDATE teacher_mcp_requests SET STATUS='done',RESULT='" . DBEscapeString( $text ) . "'" . $where );
}
