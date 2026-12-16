<?php
/**
 * Teacher MCP: student message accounts (Next > Messages)
 *
 * A few trusted students have messages, used through Claude only. Any connector
 * made by an administrator can list the accounts, give or take them away, and
 * read and send messages as one of those students (student_id). Staff see these
 * conversations in Next > Messages like any other.
 *
 * Tools have admin: true: they run as the connector's owner, who must be an
 * administrator (TeacherMcpActAsAdmin()), with no teacher_id.
 *
 * @package Teacher MCP plugin
 */

/**
 * Student message tool definitions, merged into TeacherMcpTools()
 *
 * @return array
 */
function TeacherMcpStudentMessageTools()
{
	$student = [ 'type' => 'integer', 'description' => 'Student ID of a student message account, from list_student_message_accounts.' ];

	$thread = [ 'type' => 'integer', 'description' => 'Conversation ID, from list_student_messages.' ];

	$body = [ 'type' => 'string', 'description' => 'Message text (plain text, up to 10,000 characters).' ];

	$tool = function( $def )
	{
		return $def + [ 'admin' => true, 'teacher' => false ];
	};

	return [
		'list_student_message_accounts' => $tool( [
			'title' => 'List student message accounts',
			'description' => 'The students who have a messages account (Next > Messages), with grade, whether enrolled today and unread messages. Every other student message tool takes one of their student_id.',
			'write' => null,
			'properties' => [
				'query' => [ 'type' => 'string', 'description' => 'Part of a name or a student ID; empty for all.' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolStudentAccounts',
		] ),
		'add_student_message_account' => $tool( [
			'title' => 'Give a student a messages account',
			'description' => 'Give a student (enrolled in the school this year) a messages account. Only when the user asks for it.',
			'write' => 'student_messages',
			'properties' => [ 'student_id' => [ 'type' => 'integer', 'description' => 'Student ID.' ] ],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentAccountAdd',
		] ),
		'remove_student_message_account' => $tool( [
			'title' => 'Remove a student\'s messages account',
			'description' => 'Take a student\'s messages account away. Their conversations stay (staff still see them) and come back if the account is given again. Only when the user asks for it.',
			'write' => 'student_messages',
			'properties' => [ 'student_id' => $student ],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentAccountRemove',
		] ),
		'list_student_messages' => $tool( [
			'title' => 'List a student\'s messages',
			'description' => 'A student account\'s conversations, newest first: subject, the other people, the last message and how many are unread. Also the student\'s total unread count.',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'box' => [ 'type' => 'string', 'enum' => [ 'inbox', 'starred', 'sent', 'archived', 'all' ], 'description' => 'Inbox (default: conversations someone else wrote in, not archived), starred, sent (every conversation the student wrote in), archived, or all.' ],
				'unread_only' => [ 'type' => 'boolean', 'description' => 'Only conversations with unread messages.' ],
				'query' => [ 'type' => 'string', 'description' => 'Words to find in subjects, messages or names.' ],
				'limit' => [ 'type' => 'integer', 'description' => 'At most this many conversations (default 30, at most 100).' ],
			],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentListMessages',
		] ),
		'read_student_message_thread' => $tool( [
			'title' => 'Read a student\'s conversation',
			'description' => 'One of the student\'s conversations: messages in order, who wrote each and when, and the first one the student had not read. Leaves them unread unless mark_read is true.',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'thread_id' => $thread,
				'mark_read' => [ 'type' => 'boolean', 'description' => 'Mark the conversation read for the student (default false).' ],
			],
			'required' => [ 'student_id', 'thread_id' ],
			'callback' => 'TeacherMcpToolStudentReadThread',
		] ),
		'list_student_message_recipients' => $tool( [
			'title' => 'List who a student can write to',
			'description' => 'Who a student account can write to: the school\'s teachers and administrators this year (with departments), the departments, and the other student accounts.',
			'write' => null,
			'properties' => [
				'student_id' => $student,
				'query' => [ 'type' => 'string', 'description' => 'Words to find in names or departments; empty for everyone.' ],
			],
			'required' => [ 'student_id' ],
			'callback' => 'TeacherMcpToolStudentRecipients',
		] ),
		'send_student_message' => $tool( [
			'title' => 'Send a message as a student',
			'description' => 'Start a new conversation from a student account, to staff, departments and/or other student accounts (IDs from list_student_message_recipients). Confirm the recipients, subject and text with the user before sending.',
			'write' => 'student_messages',
			'properties' => [
				'student_id' => $student,
				'staff_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Staff IDs to write to.' ],
				'department_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Departments to write to (all their members).' ],
				'account_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Other student accounts to write to (their student IDs).' ],
				'subject' => [ 'type' => 'string', 'description' => 'Subject (up to 200 characters).' ],
				'body' => $body,
			],
			'required' => [ 'student_id', 'subject', 'body' ],
			'callback' => 'TeacherMcpToolStudentSend',
		] ),
		'reply_student_message' => $tool( [
			'title' => 'Reply as a student',
			'description' => 'Add the student\'s reply to one of their conversations; everyone in it sees it. Confirm the text with the user before sending.',
			'write' => 'student_messages',
			'properties' => [
				'student_id' => $student,
				'thread_id' => $thread,
				'body' => $body,
			],
			'required' => [ 'student_id', 'thread_id', 'body' ],
			'callback' => 'TeacherMcpToolStudentReply',
		] ),
		'archive_student_message_thread' => $tool( [
			'title' => 'Archive a student\'s conversation',
			'description' => 'Move one of the student\'s conversations to their archive (archived: true) or back to the inbox (false). Only for the student; a new message brings it back.',
			'write' => 'student_messages',
			'properties' => [
				'student_id' => $student,
				'thread_id' => $thread,
				'archived' => [ 'type' => 'boolean', 'description' => 'true to archive (default), false to move back to the inbox.' ],
			],
			'required' => [ 'student_id', 'thread_id' ],
			'callback' => 'TeacherMcpToolStudentArchive',
		] ),
	];
}

/**
 * Act as the student account of the arguments (student_id)
 *
 * @param array $args Arguments.
 *
 * @return array Account.
 */
function _teacherMcpAsStudent( $args )
{
	return NextMsgActAsStudent( TeacherMcpArgInt( $args, 'student_id', true ) );
}

/**
 * A conversation for Claude, as the student
 *
 * @param array $thread NextMsgThread() result.
 *
 * @return array
 */
function _teacherMcpStudentThread( $thread )
{
	return [
		'thread_id' => $thread['id'],
		'subject' => $thread['subject'],
		'archived' => $thread['archived'],
		'starred' => $thread['starred'],
		'with' => array_map( '_teacherMcpWho', $thread['participants'] ),
		'first_unread_message_id' => $thread['firstUnreadId'],
		'messages' => array_map( function( $m )
		{
			return [
				'message_id' => $m['id'],
				'from' => $m['mine'] ? 'the student' : $m['name'] . ( $m['staffId'] < 0 ? ' (student)' : '' ),
				'from_staff_id' => $m['staffId'] > 0 ? $m['staffId'] : null,
				'from_student_id' => $m['staffId'] < 0 ? -$m['staffId'] : null,
				'sent_at' => $m['createdAt'],
				'body' => $m['body'],
			];
		}, $thread['messages'] ),
	];
}

/**
 * A participant's name, students marked
 *
 * @param array $p { staffId, name, profile }.
 *
 * @return string
 */
function _teacherMcpWho( $p )
{
	return $p['name'] . ( $p['staffId'] < 0 ? ' (student)' : '' );
}

/**
 * list_student_message_accounts
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentAccounts( $args )
{
	$query = mb_strtolower( trim( isset( $args['query'] ) && is_string( $args['query'] ) ? $args['query'] : '' ) );

	$accounts = [];

	foreach ( NextMsgStudentAccounts()['accounts'] as $a )
	{
		if ( $query !== ''
			&& (string) $a['studentId'] !== $query
			&& mb_strpos( mb_strtolower( $a['name'] . ' ' . $a['lastName'] . ', ' . $a['firstName'] ), $query ) === false )
		{
			continue;
		}

		$accounts[] = [
			'student_id' => $a['studentId'],
			'name' => $a['name'],
			'grade' => $a['grade'],
			'enrolled_today' => $a['active'],
			'unread' => $a['unread'],
		];
	}

	return [ 'accounts' => $accounts ];
}

/**
 * add_student_message_account
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentAccountAdd( $args )
{
	$student_id = TeacherMcpArgInt( $args, 'student_id', true );

	NextMsgStudentAccountSave( [ 'studentId' => $student_id ] );

	return [ 'ok' => true, 'student_id' => $student_id ] + TeacherMcpToolStudentAccounts( [] );
}

/**
 * remove_student_message_account
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentAccountRemove( $args )
{
	$student_id = TeacherMcpArgInt( $args, 'student_id', true );

	if ( ! NextMsgStudentAccountsList( [ $student_id ] ) )
	{
		NextApiSend( 404, [ 'error' => 'account_not_found' ] );
	}

	NextMsgStudentAccountSave( [ 'studentId' => $student_id, 'remove' => true ] );

	return [ 'ok' => true, 'removed_student_id' => $student_id ] + TeacherMcpToolStudentAccounts( [] );
}

/**
 * list_student_messages
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentListMessages( $args )
{
	$account = _teacherMcpAsStudent( $args );

	$box = isset( $args['box'] ) && in_array( $args['box'], [ 'inbox', 'starred', 'sent', 'archived', 'all' ], true ) ? $args['box'] : 'inbox';

	$limit = TeacherMcpArgInt( $args, 'limit' );

	$result = NextMsgThreads(
		$box,
		isset( $args['query'] ) && is_string( $args['query'] ) ? $args['query'] : '',
		! empty( $args['unread_only'] ),
		$limit ? min( 100, $limit ) : 30
	);

	return [
		'student' => [ 'student_id' => $account['studentId'], 'name' => $account['name'] ],
		'unread_total' => $result['unread'],
		'conversations' => array_map( function( $t )
		{
			return [
				'thread_id' => $t['id'],
				'subject' => $t['subject'],
				'with' => array_map( '_teacherMcpWho', $t['participants'] ),
				'last_message_at' => $t['lastMessageAt'],
				'unread' => $t['unread'],
				'archived' => $t['archived'],
				'starred' => $t['starred'],
				'last_message' => $t['last'] ? ( $t['last']['mine'] ? 'The student' : $t['last']['name'] ) . ': ' . $t['last']['body'] : null,
			];
		}, $result['threads'] ),
	];
}

/**
 * read_student_message_thread
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentReadThread( $args )
{
	_teacherMcpAsStudent( $args );

	return _teacherMcpStudentThread( NextMsgThread( TeacherMcpArgInt( $args, 'thread_id', true ), ! empty( $args['mark_read'] ) ) );
}

/**
 * list_student_message_recipients
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentRecipients( $args )
{
	_teacherMcpAsStudent( $args );

	// Staff and departments, as for a teacher.
	$result = TeacherMcpToolMessageRecipients( $args );

	$words = preg_split( '/\s+/u', mb_strtolower( trim( isset( $args['query'] ) && is_string( $args['query'] ) ? $args['query'] : '' ) ), -1, PREG_SPLIT_NO_EMPTY );

	$result['student_accounts'] = [];

	foreach ( NextMsgRecipients()['students'] as $s )
	{
		foreach ( $words as $word )
		{
			if ( mb_strpos( mb_strtolower( $s['name'] ), $word ) === false )
			{
				continue 2;
			}
		}

		$result['student_accounts'][] = [ 'student_id' => $s['studentId'], 'name' => $s['name'], 'grade' => $s['grade'] ];
	}

	return $result;
}

/**
 * send_student_message
 *
 * @param array $args Arguments.
 *
 * @return array The new conversation.
 */
function TeacherMcpToolStudentSend( $args )
{
	_teacherMcpAsStudent( $args );

	return _teacherMcpStudentThread( NextMsgSend( [
		'subject' => isset( $args['subject'] ) ? $args['subject'] : '',
		'staffIds' => _teacherMcpIntList( $args, 'staff_ids' ),
		'departmentIds' => _teacherMcpIntList( $args, 'department_ids' ),
		'accountIds' => _teacherMcpIntList( $args, 'account_ids' ),
		'body' => isset( $args['body'] ) ? $args['body'] : '',
	] ) );
}

/**
 * reply_student_message
 *
 * @param array $args Arguments.
 *
 * @return array The conversation.
 */
function TeacherMcpToolStudentReply( $args )
{
	_teacherMcpAsStudent( $args );

	return _teacherMcpStudentThread( NextMsgSend( [
		'threadId' => TeacherMcpArgInt( $args, 'thread_id', true ),
		'body' => isset( $args['body'] ) ? $args['body'] : '',
	] ) );
}

/**
 * archive_student_message_thread
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolStudentArchive( $args )
{
	_teacherMcpAsStudent( $args );

	$result = NextMsgArchive( [
		'threadId' => TeacherMcpArgInt( $args, 'thread_id', true ),
		'archived' => ! isset( $args['archived'] ) || ! empty( $args['archived'] ),
	] );

	return [ 'thread_id' => $result['threadId'], 'archived' => $result['archived'], 'unread_total' => $result['unread'] ];
}
