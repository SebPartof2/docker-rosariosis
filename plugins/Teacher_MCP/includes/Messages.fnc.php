<?php
/**
 * Teacher MCP: internal messages (Next > Messages), as a teacher
 *
 * Read and send the teacher's staff messages: their conversations, one
 * conversation's messages, who they can write to (staff and departments),
 * new messages, replies and archiving. Every tool acts as one of the
 * connector's teachers (teacher_id), and needs the connector's "messages"
 * permission (CAN_MESSAGES), for reading too: messages are private.
 *
 * @package Teacher MCP plugin
 */

/**
 * Message tool definitions, merged into TeacherMcpTools()
 *
 * messages: true, the connector needs CAN_MESSAGES.
 *
 * @return array
 */
function TeacherMcpMessageTools()
{
	$thread = [ 'type' => 'integer', 'description' => 'Conversation ID, from list_messages.' ];

	$body = [ 'type' => 'string', 'description' => 'Message text (plain text, up to 10,000 characters).' ];

	return [
		'list_messages' => [
			'title' => 'List messages',
			'description' => 'The teacher\'s internal staff conversations (Next > Messages), newest first: subject, the other people, the last message and how many are unread. Also the teacher\'s total unread count.',
			'messages' => true,
			'write' => null,
			'properties' => [
				'box' => [ 'type' => 'string', 'enum' => [ 'inbox', 'starred', 'sent', 'archived', 'all' ], 'description' => 'Inbox (default: conversations someone else wrote in, not archived), starred, sent (every conversation the teacher wrote in, including those still waiting for an answer), archived, or all.' ],
				'unread_only' => [ 'type' => 'boolean', 'description' => 'Only conversations with unread messages.' ],
				'query' => [ 'type' => 'string', 'description' => 'Words to find in subjects, messages or names.' ],
				'limit' => [ 'type' => 'integer', 'description' => 'At most this many conversations (default 30, at most 100).' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolListMessages',
		],
		'read_message_thread' => [
			'title' => 'Read a conversation',
			'description' => 'One conversation\'s messages in order, with who wrote each and when, and the first one the teacher had not read. Leaves them unread for the teacher unless mark_read is true.',
			'messages' => true,
			'write' => null,
			'properties' => [
				'thread_id' => $thread,
				'mark_read' => [ 'type' => 'boolean', 'description' => 'Mark the conversation read for the teacher (default false).' ],
				'since_message_id' => [ 'type' => 'integer', 'description' => 'Only the messages after this one (message_id from an earlier read): what is new.' ],
			],
			'required' => [ 'thread_id' ],
			'callback' => 'TeacherMcpToolReadThread',
		],
		'list_message_recipients' => [
			'title' => 'List message recipients',
			'description' => 'Who the teacher can write to: the school\'s teachers and administrators this school year (with their departments) and the departments (a department reaches its members and its sub-departments\' members).',
			'messages' => true,
			'write' => null,
			'properties' => [
				'query' => [ 'type' => 'string', 'description' => 'Words to find in names or departments; empty for everyone.' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolMessageRecipients',
		],
		'send_message' => [
			'title' => 'Send a message',
			'description' => 'Start a new conversation from the teacher, to staff members and/or departments (IDs from list_message_recipients). Confirm the recipients, subject and text with the user before sending.',
			'messages' => true,
			'write' => 'messages',
			'properties' => [
				'staff_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Staff IDs to write to.' ],
				'department_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Departments to write to (all their members).' ],
				'subject' => [ 'type' => 'string', 'description' => 'Subject (up to 200 characters).' ],
				'body' => $body,
			],
			'required' => [ 'subject', 'body' ],
			'callback' => 'TeacherMcpToolSendMessage',
		],
		'reply_message' => [
			'title' => 'Reply in a conversation',
			'description' => 'Add the teacher\'s reply to a conversation; everyone in it sees it. Confirm the text with the user before sending.',
			'messages' => true,
			'write' => 'messages',
			'properties' => [
				'thread_id' => $thread,
				'body' => $body,
			],
			'required' => [ 'thread_id', 'body' ],
			'callback' => 'TeacherMcpToolReplyMessage',
		],
		'archive_message_thread' => [
			'title' => 'Archive a conversation',
			'description' => 'Move a conversation to the teacher\'s archive (archived: true) or back to the inbox (false). Only for the teacher; a new message brings it back to the inbox.',
			'messages' => true,
			'write' => 'messages',
			'properties' => [
				'thread_id' => $thread,
				'archived' => [ 'type' => 'boolean', 'description' => 'true to archive (default), false to move back to the inbox.' ],
			],
			'required' => [ 'thread_id' ],
			'callback' => 'TeacherMcpToolArchiveThread',
		],
	];
}

/**
 * A conversation for Claude
 *
 * @param array $thread NextMsgThread() result.
 *
 * @return array
 */
function _teacherMcpThread( $thread )
{
	return [
		'thread_id' => $thread['id'],
		'subject' => $thread['subject'],
		'archived' => $thread['archived'],
		'starred' => $thread['starred'],
		'with' => array_column( $thread['participants'], 'name' ),
		'first_unread_message_id' => $thread['firstUnreadId'],
		'messages' => array_map( function( $m )
		{
			return [
				'message_id' => $m['id'],
				'from' => $m['mine'] ? 'the teacher' : $m['name'],
				'from_staff_id' => $m['staffId'],
				'sent_at' => $m['createdAt'],
				'body' => $m['body'],
			];
		}, $thread['messages'] ),
	];
}

/**
 * list_messages
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolListMessages( $args )
{
	$box = isset( $args['box'] ) && in_array( $args['box'], [ 'inbox', 'starred', 'sent', 'archived', 'all' ], true ) ? $args['box'] : 'inbox';

	$limit = TeacherMcpArgInt( $args, 'limit' );

	$result = NextMsgThreads(
		$box,
		isset( $args['query'] ) && is_string( $args['query'] ) ? $args['query'] : '',
		! empty( $args['unread_only'] ),
		$limit ? min( 100, $limit ) : 30
	);

	return [
		'unread_total' => $result['unread'],
		'conversations' => array_map( function( $t )
		{
			return [
				'thread_id' => $t['id'],
				'subject' => $t['subject'],
				'with' => array_column( $t['participants'], 'name' ),
				'last_message_at' => $t['lastMessageAt'],
				'unread' => $t['unread'],
				'archived' => $t['archived'],
				'starred' => $t['starred'],
				'last_message' => $t['last'] ? ( $t['last']['mine'] ? 'The teacher' : $t['last']['name'] ) . ': ' . $t['last']['body'] : null,
			];
		}, $result['threads'] ),
	];
}

/**
 * read_message_thread
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolReadThread( $args )
{
	$thread = _teacherMcpThread( NextMsgThread( TeacherMcpArgInt( $args, 'thread_id', true ), ! empty( $args['mark_read'] ) ) );

	$since = TeacherMcpArgInt( $args, 'since_message_id' );

	if ( $since )
	{
		$total = count( $thread['messages'] );

		$thread['messages'] = array_values( array_filter( $thread['messages'], function( $m ) use ( $since )
		{
			return $m['message_id'] > $since;
		} ) );

		$thread['messages_before'] = $total - count( $thread['messages'] );
	}

	return $thread;
}

/**
 * list_message_recipients
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolMessageRecipients( $args )
{
	$recipients = NextMsgRecipients();

	$words = preg_split( '/\s+/u', mb_strtolower( trim( isset( $args['query'] ) && is_string( $args['query'] ) ? $args['query'] : '' ) ), -1, PREG_SPLIT_NO_EMPTY );

	$match = function( $text ) use ( $words )
	{
		foreach ( $words as $word )
		{
			if ( mb_strpos( mb_strtolower( $text ), $word ) === false )
			{
				return false;
			}
		}

		return true;
	};

	$staff = [];

	foreach ( $recipients['staff'] as $s )
	{
		if ( $match( $s['name'] . ' ' . implode( ' ', $s['departments'] ) ) )
		{
			$staff[] = [
				'staff_id' => $s['staffId'],
				'name' => $s['name'],
				'role' => $s['profile'] === 'admin' ? 'administrator' : 'teacher',
				'departments' => $s['departments'],
			];
		}
	}

	$departments = [];

	foreach ( $recipients['departments'] as $d )
	{
		$title = ( $d['parentTitle'] ? $d['parentTitle'] . ' > ' : '' ) . $d['title'];

		if ( $match( $title ) )
		{
			$departments[] = [ 'department_id' => $d['id'], 'title' => $title, 'members' => $d['members'] ];
		}
	}

	return [ 'staff' => $staff, 'departments' => $departments ];
}

/**
 * Optional list of IDs
 *
 * @param array  $args Arguments.
 * @param string $name Name.
 *
 * @throws TeacherMcpToolError
 *
 * @return int[]
 */
function _teacherMcpIntList( $args, $name )
{
	if ( ! isset( $args[ $name ] ) )
	{
		return [];
	}

	if ( ! is_array( $args[ $name ] ) || count( $args[ $name ] ) > 500 )
	{
		throw new TeacherMcpToolError( $name . ' must be a list of at most 500 IDs.' );
	}

	foreach ( $args[ $name ] as $id )
	{
		if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) )
		{
			throw new TeacherMcpToolError( $name . ' must hold whole numbers (IDs).' );
		}
	}

	return array_values( array_map( 'intval', $args[ $name ] ) );
}

/**
 * send_message
 *
 * @param array $args Arguments.
 *
 * @return array The new conversation.
 */
function TeacherMcpToolSendMessage( $args )
{
	return _teacherMcpThread( NextMsgSend( [
		'subject' => isset( $args['subject'] ) ? $args['subject'] : '',
		'staffIds' => _teacherMcpIntList( $args, 'staff_ids' ),
		'departmentIds' => _teacherMcpIntList( $args, 'department_ids' ),
		'body' => isset( $args['body'] ) ? $args['body'] : '',
	] ) );
}

/**
 * reply_message
 *
 * @param array $args Arguments.
 *
 * @return array The conversation.
 */
function TeacherMcpToolReplyMessage( $args )
{
	return _teacherMcpThread( NextMsgSend( [
		'threadId' => TeacherMcpArgInt( $args, 'thread_id', true ),
		'body' => isset( $args['body'] ) ? $args['body'] : '',
	] ) );
}

/**
 * archive_message_thread
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolArchiveThread( $args )
{
	$result = NextMsgArchive( [
		'threadId' => TeacherMcpArgInt( $args, 'thread_id', true ),
		'archived' => ! isset( $args['archived'] ) || ! empty( $args['archived'] ),
	] );

	return [ 'thread_id' => $result['threadId'], 'archived' => $result['archived'], 'unread_total' => $result['unread'] ];
}
