<?php
/**
 * Claude connectors JSON API, for the Next portal (Claude connectors page)
 *
 * Same auth as the Next API: RosarioSIS session cookie, X-CSRF-Token header on POST.
 * Teachers make connectors for themselves; administrators for one or more teachers.
 * Each user sees and manages their own connectors only.
 *
 * GET  api.php?action=connectors
 * POST api.php?action=connector            { id?, title, teacherIds, canGrades, canAttendance, canMessages, canRequests, canStudents, canOfficeAttendance }
 *   canRequests, canStudents, canOfficeAttendance (administrators only): course request
 *   tools, student profile and grade tools, office absence tools, run as the owner;
 *   teacherIds may then be empty.
 * POST api.php?action=connector-secret     { id }  New client secret (the old one stops working)
 * POST api.php?action=connector-disconnect { id }  Sign Claude out (delete its tokens)
 * POST api.php?action=connector-delete     { id }
 *
 * @package Teacher MCP plugin
 */

ini_set( 'display_errors', '0' );

require_once __DIR__ . '/../Next/includes/Api.fnc.php';
require_once __DIR__ . '/includes/Common.fnc.php';

// No session cookie: answer before session_start() (see plugins/Next/api.php).
if ( empty( $_COOKIE['RosarioSIS'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

TeacherMcpBootPrepare( true );

require_once 'Warehouse.php';

if ( ! TeacherMcpBootCheck() )
{
	NextApiSend( 500, [ 'error' => 'boot_failed' ] );
}

register_shutdown_function( 'NextApiShutdown' );

ob_start();

if ( ! TeacherMcpActive() )
{
	NextApiSend( 404, [ 'error' => 'plugin_inactive' ] );
}

if ( empty( $_SESSION['STAFF_ID'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

if ( ! in_array( User( 'PROFILE' ), [ 'teacher', 'admin' ], true ) )
{
	NextApiSend( 403, [ 'error' => 'profile_not_supported' ] );
}

NextApiEnsureContext();

require_once __DIR__ . '/../Next/includes/FirstLogin.fnc.php';
require_once __DIR__ . '/../Next/includes/Section.fnc.php';

if ( NextFirstLoginPending() )
{
	NextApiSend( 403, [ 'error' => 'first_login_required' ] );
}

if ( $_SERVER['REQUEST_METHOD'] !== 'GET' )
{
	NextApiCheckCsrf();
}

TeacherMcpInstall();

/**
 * Teachers an administrator can pick: teachers of this school year in the
 * administrator's schools (any school when either has no school set)
 *
 * @return array [ staff ID => name ]
 */
function TeacherMcpPickableTeachers()
{
	if ( User( 'PROFILE' ) !== 'admin' )
	{
		return [ (int) User( 'STAFF_ID' ) => User( 'NAME' ) ];
	}

	$schools = array_values( array_filter( array_map( 'intval', explode( ',', (string) User( 'SCHOOLS' ) ) ) ) );

	$where = '';

	if ( $schools )
	{
		$where = " AND (COALESCE(SCHOOLS,'') IN ('',',')";

		foreach ( $schools as $school )
		{
			$where .= " OR SCHOOLS LIKE '%," . $school . ",%'";
		}

		$where .= ")";
	}

	$teachers_RET = DBGet( "SELECT STAFF_ID," . DisplayNameSQL() . " AS NAME
		FROM staff
		WHERE SYEAR='" . UserSyear() . "'
		AND PROFILE='teacher'" . $where . "
		ORDER BY LAST_NAME,FIRST_NAME" );

	$teachers = [];

	foreach ( (array) $teachers_RET as $teacher )
	{
		$teachers[ (int) $teacher['STAFF_ID'] ] = $teacher['NAME'];
	}

	return $teachers;
}

/**
 * One of the user's connectors
 *
 * @param int $id Connector ID.
 *
 * @return array Connector.
 */
function TeacherMcpOwnConnector( $id )
{
	$connector = TeacherMcpConnector( 'ID', (int) $id );

	if ( ! $connector
		|| (int) $connector['OWNER_STAFF_ID'] !== (int) User( 'STAFF_ID' )
		|| (string) $connector['SYEAR'] !== (string) UserSyear() )
	{
		NextApiSend( 404, [ 'error' => 'connector_not_found' ] );
	}

	return $connector;
}

/**
 * Connectors page payload
 *
 * @return array
 */
function TeacherMcpConnectorsPayload()
{
	$rows = DBGet( "SELECT ID
		FROM teacher_mcp_connectors
		WHERE OWNER_STAFF_ID='" . (int) User( 'STAFF_ID' ) . "'
		AND SYEAR='" . UserSyear() . "'
		ORDER BY CREATED_AT,ID" );

	$now = date( 'Y-m-d H:i:s' );

	$connectors = [];

	foreach ( (array) $rows as $row )
	{
		$connector = TeacherMcpConnector( 'ID', $row['ID'] );

		$teachers = [];

		foreach ( TeacherMcpConnectorTeachers( $connector ) as $staff_id => $name )
		{
			$teachers[] = [ 'id' => $staff_id, 'name' => $name ];
		}

		$connectors[] = [
			'id' => (int) $connector['ID'],
			'title' => $connector['TITLE'],
			'clientId' => $connector['CLIENT_ID'],
			'teachers' => $teachers,
			'canGrades' => $connector['CAN_GRADES'] === 'Y',
			'canAttendance' => $connector['CAN_ATTENDANCE'] === 'Y',
			'canRequests' => $connector['CAN_REQUESTS'] === 'Y',
			'canStudents' => $connector['CAN_STUDENTS'] === 'Y',
			'canOfficeAttendance' => $connector['CAN_OFFICE_ATTENDANCE'] === 'Y',
			'canMessages' => $connector['CAN_MESSAGES'] === 'Y',
			'createdAt' => $connector['CREATED_AT'],
			'lastUsedAt' => $connector['LAST_USED_AT'],
			'connected' => (bool) DBGetOne( "SELECT 1
				FROM teacher_mcp_tokens
				WHERE CONNECTOR_ID='" . (int) $connector['ID'] . "'
				AND KIND IN ('access','refresh')
				AND EXPIRES_AT>'" . $now . "'
				LIMIT 1" ),
			'usable' => (bool) TeacherMcpOwner( $connector ),
		];
	}

	$pickable = [];

	if ( User( 'PROFILE' ) === 'admin' )
	{
		foreach ( TeacherMcpPickableTeachers() as $staff_id => $name )
		{
			$pickable[] = [ 'id' => $staff_id, 'name' => $name ];
		}
	}

	return [
		'serverUrl' => TeacherMcpServerUrl(),
		'callbackUrl' => 'https://claude.ai/api/mcp/auth_callback',
		'chooseTeachers' => User( 'PROFILE' ) === 'admin',
		'teachers' => $pickable,
		'connectors' => $connectors,
	];
}

$action = isset( $_GET['action'] ) ? (string) $_GET['action'] : '';

switch ( $_SERVER['REQUEST_METHOD'] . ' ' . $action )
{
	case 'GET connectors':

		NextApiSend( 200, TeacherMcpConnectorsPayload() );

	case 'POST connector':

		$body = NextApiJsonBody();

		$id = (int) issetVal( $body['id'] );

		$current = $id ? TeacherMcpOwnConnector( $id ) : null;

		$title = NextApiText( issetVal( $body['title'], '' ), 100 );

		if ( $title === '' )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'title' ] );
		}

		if ( User( 'PROFILE' ) === 'admin' )
		{
			$pickable = TeacherMcpPickableTeachers();

			$teacher_ids = array_values( array_unique( array_map( 'intval', (array) issetVal( $body['teacherIds'], [] ) ) ) );

			$owner_only = false;

			foreach ( TeacherMcpOwnerPermissions() as $permission )
			{
				$owner_only = $owner_only || ! empty( $body[ $permission['payload'] ] );
			}

			if ( ( ! $teacher_ids && ! $owner_only ) || count( $teacher_ids ) > 100 )
			{
				NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'teacherIds' ] );
			}

			foreach ( $teacher_ids as $teacher_id )
			{
				if ( ! isset( $pickable[ $teacher_id ] ) )
				{
					NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'teacherIds' ] );
				}
			}
		}
		else
		{
			// A teacher's connector acts for that teacher only.
			$teacher_ids = [ (int) User( 'STAFF_ID' ) ];
		}

		$columns = [
			'TITLE' => $title,
			'TEACHER_IDS' => ',' . implode( ',', $teacher_ids ) . ',',
			'CAN_GRADES' => ! empty( $body['canGrades'] ) ? 'Y' : '',
			'CAN_ATTENDANCE' => ! empty( $body['canAttendance'] ) ? 'Y' : '',
			'CAN_MESSAGES' => ! empty( $body['canMessages'] ) ? 'Y' : '',
		];

		// Administrators' permissions (course requests, student profiles and grades).
		foreach ( TeacherMcpOwnerPermissions() as $permission )
		{
			$columns[ $permission['column'] ] = User( 'PROFILE' ) === 'admin'
				&& ! empty( $body[ $permission['payload'] ] ) ? 'Y' : '';
		}

		$secret = null;

		if ( $current )
		{
			DBUpdate( 'teacher_mcp_connectors', $columns, [ 'ID' => $id ] );
		}
		else
		{
			if ( (int) DBGetOne( "SELECT COUNT(1)
				FROM teacher_mcp_connectors
				WHERE OWNER_STAFF_ID='" . (int) User( 'STAFF_ID' ) . "'" ) >= 20 )
			{
				NextApiSend( 409, [ 'error' => 'too_many_connectors' ] );
			}

			$secret = TeacherMcpRandom( 'tms_' );

			DBInsert( 'teacher_mcp_connectors', $columns + [
				'SYEAR' => UserSyear(),
				'OWNER_STAFF_ID' => (int) User( 'STAFF_ID' ),
				'CLIENT_ID' => 'rosario_' . bin2hex( random_bytes( 12 ) ),
				'CLIENT_SECRET_HASH' => TeacherMcpHash( $secret ),
			] );

			$id = (int) DBLastInsertID();
		}

		NextApiSend( 200, [ 'id' => $id, 'clientSecret' => $secret ] + TeacherMcpConnectorsPayload() );

	case 'POST connector-secret':

		$connector = TeacherMcpOwnConnector( issetVal( NextApiJsonBody()['id'] ) );

		$secret = TeacherMcpRandom( 'tms_' );

		DBQuery( "UPDATE teacher_mcp_connectors
			SET CLIENT_SECRET_HASH='" . TeacherMcpHash( $secret ) . "'
			WHERE ID='" . (int) $connector['ID'] . "'" );

		NextApiSend( 200, [ 'id' => (int) $connector['ID'], 'clientSecret' => $secret ] + TeacherMcpConnectorsPayload() );

	case 'POST connector-disconnect':

		$connector = TeacherMcpOwnConnector( issetVal( NextApiJsonBody()['id'] ) );

		DBQuery( "DELETE FROM teacher_mcp_tokens
			WHERE CONNECTOR_ID='" . (int) $connector['ID'] . "'" );

		NextApiSend( 200, TeacherMcpConnectorsPayload() );

	case 'POST connector-delete':

		$connector = TeacherMcpOwnConnector( issetVal( NextApiJsonBody()['id'] ) );

		DBQuery( "DELETE FROM teacher_mcp_connectors
			WHERE ID='" . (int) $connector['ID'] . "'" );

		NextApiSend( 200, TeacherMcpConnectorsPayload() );

	default:

		NextApiSend( 404, [ 'error' => 'unknown_action' ] );
}
