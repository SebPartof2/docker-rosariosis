<?php
/**
 * Internal staff messages
 *
 * Conversations between teachers and administrators of the school: a subject,
 * participants and messages in order. Sent to people or to whole departments
 * (their members this school year, sub-departments included). Plain text.
 *
 * Each participant has their own read state and archive flag; a new message
 * brings an archived conversation back to the inbox. Staff IDs change at
 * Rollover, so a user's earlier IDs (staff.ROLLOVER_ID chain) count as theirs.
 *
 * Used by Next (api.php) and by the Teacher MCP tools, which act as a teacher.
 *
 * @package Next
 */

/**
 * Create the tables on first use
 */
function NextMsgInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('next_msg_messages') IS NOT NULL" ) )
	{
		DBQuery( file_get_contents( __DIR__ . '/../messaging.sql' ) );

		return;
	}

	// Added after the first release.
	if ( ! DBGetOne( "SELECT 1 FROM information_schema.columns
		WHERE table_name='next_msg_participants' AND column_name='starred'" ) )
	{
		DBQuery( "ALTER TABLE next_msg_participants ADD COLUMN starred boolean NOT NULL DEFAULT false" );
	}
}

/**
 * The user's staff IDs: this year's and earlier years' (ROLLOVER_ID chain)
 *
 * @return int[] Current ID first.
 */
function _nextMsgMe()
{
	static $cache = [];

	$staff_id = (int) User( 'STAFF_ID' );

	if ( isset( $cache[ $staff_id ] ) )
	{
		return $cache[ $staff_id ];
	}

	$ids = [ $staff_id ];

	$rollover_id = (int) DBGetOne( "SELECT ROLLOVER_ID FROM staff WHERE STAFF_ID='" . $staff_id . "'" );

	// At most 50 years back; stops on a loop.
	for ( $i = 0; $rollover_id && $i < 50 && ! in_array( $rollover_id, $ids, true ); $i++ )
	{
		$ids[] = $rollover_id;

		$rollover_id = (int) DBGetOne( "SELECT ROLLOVER_ID FROM staff WHERE STAFF_ID='" . $rollover_id . "'" );
	}

	return $cache[ $staff_id ] = $ids;
}

/**
 * SQL list of the user's staff IDs
 *
 * @return string
 */
function _nextMsgMeSQL()
{
	return implode( ',', _nextMsgMe() );
}

/**
 * Names of staff IDs (any school year)
 *
 * @param int[] $ids Staff IDs.
 *
 * @return array [ staff ID => [ name, profile, person ] ] person: one key per person across years.
 */
function _nextMsgPeople( $ids )
{
	$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

	if ( ! $ids )
	{
		return [];
	}

	$rows = DBGet( "SELECT STAFF_ID,FIRST_NAME,LAST_NAME,PROFILE,USERNAME
		FROM staff
		WHERE STAFF_ID IN (" . implode( ',', $ids ) . ")" );

	$people = [];

	foreach ( (array) $rows as $row )
	{
		$people[ (int) $row['STAFF_ID'] ] = [
			'name' => trim( $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'] ),
			'profile' => $row['PROFILE'],
			'person' => $row['USERNAME'] ? 'u:' . mb_strtolower( $row['USERNAME'] ) : 's:' . (int) $row['STAFF_ID'],
		];
	}

	return $people;
}

/**
 * Participants of conversations, one entry per person
 *
 * @param int[] $thread_ids Conversation IDs.
 *
 * @return array [ thread ID => [ { staffId, name, profile } ] ] Without the user.
 */
function _nextMsgParticipants( $thread_ids )
{
	if ( ! $thread_ids )
	{
		return [];
	}

	$rows = DBGet( "SELECT THREAD_ID,STAFF_ID
		FROM next_msg_participants
		WHERE THREAD_ID IN (" . implode( ',', array_map( 'intval', $thread_ids ) ) . ")
		ORDER BY STAFF_ID DESC" );

	$people = _nextMsgPeople( array_column( (array) $rows, 'STAFF_ID' ) );

	$me = _nextMsgPeople( _nextMsgMe() );

	$my_keys = array_column( $me, 'person' );

	$out = [];
	$seen = [];

	foreach ( (array) $rows as $row )
	{
		$thread_id = (int) $row['THREAD_ID'];
		$staff_id = (int) $row['STAFF_ID'];

		$person = isset( $people[ $staff_id ] ) ? $people[ $staff_id ] : null;

		$key = $person ? $person['person'] : 's:' . $staff_id;

		if ( in_array( $staff_id, _nextMsgMe(), true )
			|| in_array( $key, $my_keys, true )
			|| isset( $seen[ $thread_id ][ $key ] ) )
		{
			continue;
		}

		// Highest staff ID first: the newest school year's.
		$seen[ $thread_id ][ $key ] = true;

		$out[ $thread_id ][] = [
			'staffId' => $staff_id,
			'name' => $person ? $person['name'] : 'Former staff',
			'profile' => $person ? $person['profile'] : null,
		];
	}

	return $out;
}

/**
 * The user's conversations
 *
 * The inbox holds the conversations with a message from someone else: one the
 * user started waits in Sent until somebody answers.
 *
 * @param string $box         inbox, starred, sent (every conversation the user
 *                            wrote in), archived or all.
 * @param string $query       Words to find in the subject, messages or names.
 * @param bool   $unread_only Only conversations with unread messages.
 * @param int    $limit       At most (1-200).
 *
 * @return array { threads: [ { id, subject, lastMessageAt, archived, starred, unread, participants, last: { staffId, name, mine, body } } ], unread }
 */
function NextMsgThreads( $box = 'inbox', $query = '', $unread_only = false, $limit = 100 )
{
	NextMsgInstall();

	$me = _nextMsgMeSQL();

	$having = 'TRUE';

	$where = '';

	if ( $box === 'archived' )
	{
		$having = 'BOOL_AND(p.ARCHIVED)';
	}
	elseif ( $box === 'starred' )
	{
		$having = 'BOOL_OR(p.STARRED)';
	}
	elseif ( $box === 'sent' )
	{
		$where .= " AND EXISTS (SELECT 1 FROM next_msg_messages mm
			WHERE mm.THREAD_ID=t.ID AND mm.STAFF_ID IN (" . $me . "))";
	}
	elseif ( $box !== 'all' )
	{
		// Inbox: not archived, and someone else wrote in it.
		$having = 'NOT BOOL_AND(p.ARCHIVED)';

		$where .= " AND EXISTS (SELECT 1 FROM next_msg_messages mm
			WHERE mm.THREAD_ID=t.ID AND mm.STAFF_ID NOT IN (" . $me . "))";
	}

	foreach ( preg_split( '/\s+/u', trim( (string) $query ), -1, PREG_SPLIT_NO_EMPTY ) as $word )
	{
		$like = "'%" . DBEscapeString( mb_strtolower( mb_substr( $word, 0, 50 ) ) ) . "%'";

		$where .= " AND (LOWER(t.SUBJECT) LIKE " . $like . "
			OR EXISTS (SELECT 1 FROM next_msg_messages mm WHERE mm.THREAD_ID=t.ID AND LOWER(mm.BODY) LIKE " . $like . ")
			OR EXISTS (SELECT 1 FROM next_msg_participants pp JOIN staff ss ON ss.STAFF_ID=pp.STAFF_ID
				WHERE pp.THREAD_ID=t.ID AND LOWER(ss.FIRST_NAME||' '||ss.LAST_NAME) LIKE " . $like . "))";
	}

	$limit = max( 1, min( 200, (int) $limit ) );

	$rows = DBGet( "SELECT t.ID,t.SUBJECT,t.LAST_MESSAGE_AT,BOOL_AND(p.ARCHIVED) AS ARCHIVED,
		BOOL_OR(p.STARRED) AS STARRED,MAX(p.LAST_READ_ID) AS LAST_READ,
		(SELECT COUNT(1) FROM next_msg_messages m
			WHERE m.THREAD_ID=t.ID
			AND m.STAFF_ID NOT IN (" . $me . ")
			AND m.ID>MAX(p.LAST_READ_ID)) AS UNREAD
		FROM next_msg_threads t
		JOIN next_msg_participants p ON p.THREAD_ID=t.ID AND p.STAFF_ID IN (" . $me . ")
		WHERE TRUE" . $where . "
		GROUP BY t.ID
		HAVING " . $having . "
		ORDER BY t.LAST_MESSAGE_AT DESC,t.ID DESC
		LIMIT " . ( $unread_only ? 1000 : $limit ) );

	$rows = array_values( (array) $rows );

	if ( $unread_only )
	{
		$rows = array_slice( array_values( array_filter( $rows, function( $row )
		{
			return (int) $row['UNREAD'] > 0;
		} ) ), 0, $limit );
	}

	$ids = array_map( 'intval', array_column( $rows, 'ID' ) );

	$participants = _nextMsgParticipants( $ids );

	$last = [];

	if ( $ids )
	{
		$last_rows = DBGet( "SELECT DISTINCT ON (THREAD_ID) THREAD_ID,STAFF_ID,BODY
			FROM next_msg_messages
			WHERE THREAD_ID IN (" . implode( ',', $ids ) . ")
			ORDER BY THREAD_ID,ID DESC" );

		$people = _nextMsgPeople( array_column( (array) $last_rows, 'STAFF_ID' ) );

		foreach ( (array) $last_rows as $row )
		{
			$staff_id = (int) $row['STAFF_ID'];

			$last[ (int) $row['THREAD_ID'] ] = [
				'staffId' => $staff_id,
				'name' => isset( $people[ $staff_id ] ) ? $people[ $staff_id ]['name'] : 'Former staff',
				'mine' => in_array( $staff_id, _nextMsgMe(), true ),
				'body' => mb_substr( preg_replace( '/\s+/u', ' ', $row['BODY'] ), 0, 160 ),
			];
		}
	}

	$threads = [];

	foreach ( $rows as $row )
	{
		$id = (int) $row['ID'];

		$threads[] = [
			'id' => $id,
			'subject' => $row['SUBJECT'],
			'lastMessageAt' => substr( $row['LAST_MESSAGE_AT'], 0, 19 ),
			'archived' => _nextMsgBool( $row['ARCHIVED'] ),
			'starred' => _nextMsgBool( $row['STARRED'] ),
			'unread' => (int) $row['UNREAD'],
			'participants' => isset( $participants[ $id ] ) ? $participants[ $id ] : [],
			'last' => isset( $last[ $id ] ) ? $last[ $id ] : null,
		];
	}

	return [
		'threads' => $threads,
		'unread' => NextMsgUnreadCount(),
	];
}

/**
 * PostgreSQL boolean as PHP
 *
 * @param mixed $value t/f.
 *
 * @return bool
 */
function _nextMsgBool( $value )
{
	return $value === true || $value === 't' || $value === '1' || $value === 1;
}

/**
 * Unread messages of the user, in all conversations
 *
 * @return int
 */
function NextMsgUnreadCount()
{
	NextMsgInstall();

	$me = _nextMsgMeSQL();

	return (int) DBGetOne( "SELECT COUNT(1)
		FROM next_msg_messages m
		JOIN (SELECT THREAD_ID,MAX(LAST_READ_ID) AS LAST_READ
			FROM next_msg_participants
			WHERE STAFF_ID IN (" . $me . ")
			GROUP BY THREAD_ID) r ON r.THREAD_ID=m.THREAD_ID
		WHERE m.ID>r.LAST_READ
		AND m.STAFF_ID NOT IN (" . $me . ")" );
}

/**
 * A conversation of the user, or a 404
 *
 * @param int $id Conversation ID.
 *
 * @return array DB row.
 */
function _nextMsgOwnThread( $id )
{
	NextMsgInstall();

	$row = DBGet( "SELECT t.ID,t.SUBJECT,t.CREATED_AT,BOOL_AND(p.ARCHIVED) AS ARCHIVED,
		BOOL_OR(p.STARRED) AS STARRED,MAX(p.LAST_READ_ID) AS LAST_READ
		FROM next_msg_threads t
		JOIN next_msg_participants p ON p.THREAD_ID=t.ID AND p.STAFF_ID IN (" . _nextMsgMeSQL() . ")
		WHERE t.ID='" . (int) $id . "'
		GROUP BY t.ID" );

	if ( ! $row )
	{
		NextApiSend( 404, [ 'error' => 'thread_not_found' ] );
	}

	return $row[1];
}

/**
 * A conversation with its messages
 *
 * @param int  $id        Conversation ID.
 * @param bool $mark_read Mark its messages read.
 *
 * @return array { id, subject, archived, starred, participants, firstUnreadId, messages: [ { id, staffId, name, mine, body, createdAt } ], unread }
 */
function NextMsgThread( $id, $mark_read = true )
{
	$thread = _nextMsgOwnThread( $id );

	$id = (int) $thread['ID'];

	$rows = DBGet( "SELECT ID,STAFF_ID,BODY,CREATED_AT
		FROM next_msg_messages
		WHERE THREAD_ID='" . $id . "'
		ORDER BY ID" );

	$people = _nextMsgPeople( array_column( (array) $rows, 'STAFF_ID' ) );

	$me = _nextMsgMe();

	$messages = [];
	$first_unread = null;
	$last_id = 0;

	foreach ( (array) $rows as $row )
	{
		$staff_id = (int) $row['STAFF_ID'];
		$mine = in_array( $staff_id, $me, true );

		if ( ! $mine && ! $first_unread && (int) $row['ID'] > (int) $thread['LAST_READ'] )
		{
			$first_unread = (int) $row['ID'];
		}

		$last_id = (int) $row['ID'];

		$messages[] = [
			'id' => (int) $row['ID'],
			'staffId' => $staff_id,
			'name' => isset( $people[ $staff_id ] ) ? $people[ $staff_id ]['name'] : 'Former staff',
			'mine' => $mine,
			'body' => $row['BODY'],
			'createdAt' => substr( $row['CREATED_AT'], 0, 19 ),
		];
	}

	if ( $mark_read && $last_id > (int) $thread['LAST_READ'] )
	{
		DBQuery( "UPDATE next_msg_participants
			SET LAST_READ_ID='" . $last_id . "'
			WHERE THREAD_ID='" . $id . "'
			AND STAFF_ID IN (" . _nextMsgMeSQL() . ")" );
	}

	$participants = _nextMsgParticipants( [ $id ] );

	return [
		'id' => $id,
		'subject' => $thread['SUBJECT'],
		'archived' => _nextMsgBool( $thread['ARCHIVED'] ),
		'starred' => _nextMsgBool( $thread['STARRED'] ),
		'participants' => isset( $participants[ $id ] ) ? $participants[ $id ] : [],
		'firstUnreadId' => $first_unread,
		'messages' => $messages,
		'unread' => NextMsgUnreadCount(),
	];
}

/**
 * Who the user can write to: the school's teachers and administrators this year, and departments
 *
 * @return array { staff: [ { staffId, name, profile, departments } ], departments: [ { id, title, parentTitle, members } ] }
 */
function NextMsgRecipients()
{
	require_once __DIR__ . '/Departments.fnc.php';

	NextDeptInstall();

	$me = (int) User( 'STAFF_ID' );

	$staff = array_values( array_filter( NextAddDepartments( _nextDeptStaff() ), function( $s ) use ( $me )
	{
		return $s['staffId'] !== $me;
	} ) );

	$departments = _nextDepartments();

	$titles = array_column( $departments, 'title', 'id' );

	return [
		'staff' => array_map( function( $s )
		{
			return [
				'staffId' => $s['staffId'],
				'name' => $s['firstName'] . ' ' . $s['lastName'],
				'profile' => $s['profile'],
				'departments' => array_map( function( $d )
				{
					return $d['title'] . ( $d['lead'] ? ' (Lead)' : '' );
				}, $s['departments'] ),
			];
		}, $staff ),
		'departments' => array_map( function( $d ) use ( $titles )
		{
			return [
				'id' => $d['id'],
				'title' => $d['title'],
				'parentTitle' => $d['parentId'] && isset( $titles[ $d['parentId'] ] ) ? $titles[ $d['parentId'] ] : null,
				'members' => count( _nextMsgDepartmentStaff( $d['id'] ) ),
			];
		}, $departments ),
	];
}

/**
 * Members of a department this school year, its sub-departments' included
 *
 * @param int $department_id Department ID.
 *
 * @return int[] Staff IDs.
 */
function _nextMsgDepartmentStaff( $department_id )
{
	static $cache = [];

	$department_id = (int) $department_id;

	if ( ! isset( $cache[ $department_id ] ) )
	{
		$rows = DBGet( "SELECT DISTINCT ds.STAFF_ID
			FROM next_department_staff ds
			JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
			WHERE (d.ID='" . $department_id . "' OR d.PARENT_ID='" . $department_id . "')
			AND d.SCHOOL_ID='" . UserSchool() . "'
			AND ds.SYEAR='" . UserSyear() . "'" );

		$cache[ $department_id ] = array_map( 'intval', array_column( (array) $rows, 'STAFF_ID' ) );
	}

	return $cache[ $department_id ];
}

/**
 * Message text: trimmed, at most 10,000 characters
 *
 * @param mixed $value Text.
 *
 * @return string Not escaped.
 */
function _nextMsgBody( $value )
{
	$text = is_string( $value ) ? str_replace( "\r\n", "\n", $value ) : '';

	$text = trim( preg_replace( '/[^\P{C}\n\t]/u', '', $text ) );

	if ( $text === '' )
	{
		NextApiSend( 400, [ 'error' => 'body_required' ] );
	}

	if ( mb_strlen( $text ) > 10000 )
	{
		NextApiSend( 400, [ 'error' => 'body_too_long' ] );
	}

	return $text;
}

/**
 * Send a message: a reply in a conversation, or a new conversation
 *
 * @param array $body { threadId, body } or { subject, staffIds, departmentIds, body }
 *
 * @return array The conversation (NextMsgThread()).
 */
function NextMsgSend( $body )
{
	NextMsgInstall();

	$text = _nextMsgBody( isset( $body['body'] ) ? $body['body'] : '' );

	$me = (int) User( 'STAFF_ID' );

	$thread_id = isset( $body['threadId'] ) ? (int) $body['threadId'] : 0;

	if ( $thread_id )
	{
		_nextMsgOwnThread( $thread_id );
	}
	else
	{
		$subject = isset( $body['subject'] ) && is_string( $body['subject'] ) ?
			trim( preg_replace( '/\s+/u', ' ', $body['subject'] ) ) : '';

		if ( $subject === '' )
		{
			NextApiSend( 400, [ 'error' => 'subject_required' ] );
		}

		$subject = mb_substr( $subject, 0, 200 );

		require_once __DIR__ . '/Departments.fnc.php';

		NextDeptInstall();

		$allowed = array_column( _nextDeptStaff(), 'staffId' );

		$recipients = [];

		foreach ( (array) ( isset( $body['staffIds'] ) ? $body['staffIds'] : [] ) as $staff_id )
		{
			if ( ! in_array( (int) $staff_id, $allowed, true ) )
			{
				NextApiSend( 400, [ 'error' => 'bad_recipient', 'staffId' => (int) $staff_id ] );
			}

			$recipients[] = (int) $staff_id;
		}

		$department_ids = array_column( _nextDepartments(), 'id' );

		foreach ( (array) ( isset( $body['departmentIds'] ) ? $body['departmentIds'] : [] ) as $department_id )
		{
			if ( ! in_array( (int) $department_id, $department_ids, true ) )
			{
				NextApiSend( 400, [ 'error' => 'bad_department', 'departmentId' => (int) $department_id ] );
			}

			$recipients = array_merge( $recipients, array_intersect( _nextMsgDepartmentStaff( $department_id ), $allowed ) );
		}

		$student_ids = array_map( 'intval', (array) ( isset( $body['studentIds'] ) ? $body['studentIds'] : [] ) );

		if ( $student_ids )
		{
			require_once __DIR__ . '/Student.fnc.php';

			$visible = AllowUse( 'Students/Student.php' ) ? NextStudentsVisible( $student_ids ) : [];

			foreach ( $student_ids as $student_id )
			{
				if ( ! isset( $visible[ $student_id ] ) )
				{
					NextApiSend( 400, [ 'error' => 'bad_student', 'studentId' => $student_id ] );
				}

				$recipients = array_merge( $recipients, array_intersect( _nextMsgStudentTeachers( $student_id ), $allowed ) );
			}
		}

		$recipients = array_values( array_diff( array_unique( $recipients ), [ $me ] ) );

		if ( ! $recipients )
		{
			NextApiSend( 400, [ 'error' => 'no_recipients' ] );
		}

		if ( count( $recipients ) > 500 )
		{
			NextApiSend( 400, [ 'error' => 'too_many_recipients' ] );
		}

		$thread_id = (int) DBSeqNextID( 'next_msg_threads_id_seq' );

		$sql = "INSERT INTO next_msg_threads (ID,SCHOOL_ID,SUBJECT,CREATED_BY)
			VALUES ('" . $thread_id . "','" . UserSchool() . "','" . DBEscapeString( $subject ) . "','" . $me . "');";

		foreach ( array_merge( [ $me ], $recipients ) as $staff_id )
		{
			$sql .= "INSERT INTO next_msg_participants (THREAD_ID,STAFF_ID)
				VALUES ('" . $thread_id . "','" . $staff_id . "');";
		}

		DBQuery( $sql );
	}

	$message_id = (int) DBSeqNextID( 'next_msg_messages_id_seq' );

	// The author has read up to their own message; everyone sees the conversation in their inbox again.
	DBQuery( "INSERT INTO next_msg_messages (ID,THREAD_ID,STAFF_ID,BODY)
		VALUES ('" . $message_id . "','" . $thread_id . "','" . $me . "','" . DBEscapeString( $text ) . "');
		UPDATE next_msg_threads SET LAST_MESSAGE_AT=CURRENT_TIMESTAMP WHERE ID='" . $thread_id . "';
		UPDATE next_msg_participants SET ARCHIVED=FALSE WHERE THREAD_ID='" . $thread_id . "';
		UPDATE next_msg_participants SET LAST_READ_ID='" . $message_id . "'
			WHERE THREAD_ID='" . $thread_id . "'
			AND STAFF_ID IN (" . _nextMsgMeSQL() . ");" );

	return NextMsgThread( $thread_id, false );
}

/**
 * Archive or unarchive a conversation, for the user only
 *
 * @param array $body { threadId, archived }
 *
 * @return array { threadId, archived, unread }
 */
function NextMsgArchive( $body )
{
	$thread = _nextMsgOwnThread( isset( $body['threadId'] ) ? (int) $body['threadId'] : 0 );

	$archived = ! empty( $body['archived'] );

	DBQuery( "UPDATE next_msg_participants
		SET ARCHIVED=" . ( $archived ? 'TRUE' : 'FALSE' ) . "
		WHERE THREAD_ID='" . (int) $thread['ID'] . "'
		AND STAFF_ID IN (" . _nextMsgMeSQL() . ")" );

	return [
		'threadId' => (int) $thread['ID'],
		'archived' => $archived,
		'unread' => NextMsgUnreadCount(),
	];
}

/**
 * Star or unstar a conversation, for the user only
 *
 * @param array $body { threadId, starred }
 *
 * @return array { threadId, starred }
 */
function NextMsgStar( $body )
{
	$thread = _nextMsgOwnThread( isset( $body['threadId'] ) ? (int) $body['threadId'] : 0 );

	$starred = ! empty( $body['starred'] );

	DBQuery( "UPDATE next_msg_participants
		SET STARRED=" . ( $starred ? 'TRUE' : 'FALSE' ) . "
		WHERE THREAD_ID='" . (int) $thread['ID'] . "'
		AND STAFF_ID IN (" . _nextMsgMeSQL() . ")" );

	return [
		'threadId' => (int) $thread['ID'],
		'starred' => $starred,
	];
}

/**
 * A student's teachers (main and secondary) this school year
 *
 * The sections the student is in today; a student with none (dropped, or the
 * year not started) gets the teachers of every section they had this year.
 *
 * @param int $student_id Student ID.
 *
 * @return int[] Staff IDs.
 */
function _nextMsgStudentTeachers( $student_id )
{
	$base = "FROM schedule s,course_periods cp
		WHERE s.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		AND s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'";

	$today = "AND s.START_DATE<='" . DBDate() . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . DBDate() . "')";

	$ids = [];

	foreach ( [ $today, '' ] as $when )
	{
		$rows = DBGet( "SELECT cp.TEACHER_ID,cp.SECONDARY_TEACHER_ID " . $base . " " . $when );

		foreach ( (array) $rows as $row )
		{
			foreach ( [ $row['TEACHER_ID'], $row['SECONDARY_TEACHER_ID'] ] as $id )
			{
				if ( $id )
				{
					$ids[] = (int) $id;
				}
			}
		}

		if ( $ids )
		{
			break;
		}
	}

	return array_values( array_unique( $ids ) );
}

/**
 * A student's teachers, to write to them all
 *
 * @param int $student_id Student ID.
 *
 * @return array { studentId, name, teachers: [ { staffId, name } ] }
 */
function NextMsgStudentTeachers( $student_id )
{
	require_once __DIR__ . '/Student.fnc.php';
	require_once __DIR__ . '/Departments.fnc.php';

	$visible = AllowUse( 'Students/Student.php' ) ? NextStudentsVisible( [ $student_id ] ) : [];

	if ( ! isset( $visible[ $student_id ] ) )
	{
		NextApiSend( 404, [ 'error' => 'student_not_found' ] );
	}

	$allowed = array_column( _nextDeptStaff(), 'staffId' );

	$ids = array_values( array_intersect( _nextMsgStudentTeachers( $student_id ), $allowed ) );

	$people = _nextMsgPeople( $ids );

	$teachers = [];

	foreach ( $ids as $id )
	{
		if ( isset( $people[ $id ] ) )
		{
			$teachers[] = [ 'staffId' => $id, 'name' => $people[ $id ]['name'] ];
		}
	}

	usort( $teachers, function( $a, $b )
	{
		return strcasecmp( $a['name'], $b['name'] );
	} );

	return [
		'studentId' => (int) $student_id,
		'name' => $visible[ $student_id ],
		'teachers' => $teachers,
	];
}
