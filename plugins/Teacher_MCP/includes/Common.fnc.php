<?php
/**
 * Teacher MCP: boot, URLs, tables, connectors and tokens
 *
 * @package Teacher MCP plugin
 */

/**
 * Session handler that keeps nothing
 *
 * The MCP and token endpoints are called by Claude's servers, without a
 * RosarioSIS cookie. RosarioSIS still needs a session (Warehouse.php,
 * SimDate()), so each request gets an empty one that is never saved.
 */
class TeacherMcpNoSession implements SessionHandlerInterface
{
	public function open( $path, $name ): bool
	{
		return true;
	}

	public function close(): bool
	{
		return true;
	}

	#[\ReturnTypeWillChange]
	public function read( $id )
	{
		return '';
	}

	public function write( $id, $data ): bool
	{
		return true;
	}

	public function destroy( $id ): bool
	{
		return true;
	}

	#[\ReturnTypeWillChange]
	public function gc( $max_lifetime )
	{
		return 0;
	}
}

/**
 * Prepare to boot RosarioSIS
 *
 * Then require Warehouse.php at the top level of the endpoint (its configuration
 * variables must be globals), then call TeacherMcpBootCheck():
 *
 *     TeacherMcpBootPrepare( false );
 *     require_once 'Warehouse.php';
 *     TeacherMcpBootCheck() || ...;
 *
 * @param bool $with_cookie Use the browser's RosarioSIS session (authorize.php, api.php),
 *                          else an empty session that is never saved (mcp.php, token.php).
 */
function TeacherMcpBootPrepare( $with_cookie )
{
	if ( ! $with_cookie )
	{
		// Never bind a browser's real session, never send a cookie.
		unset( $_COOKIE['RosarioSIS'] );

		ini_set( 'session.use_cookies', '0' );
		ini_set( 'session.use_only_cookies', '1' );
		ini_set( 'session.use_trans_sid', '0' );

		session_set_save_handler( new TeacherMcpNoSession(), true );
	}

	// RosarioSIS includes files relative to its root.
	chdir( __DIR__ . '/../../..' );

	// Warehouse.php may print HTML (database error): capture it.
	ob_start();
}

/**
 * Wait for one of the slots for calls working at once (TEACHER_MCP_MAX_CONCURRENT, default 4)
 *
 * File locks, released when the request ends. Waits up to 30 seconds.
 *
 * @return resource|false Lock (keep it until the request ends), false when still busy.
 */
function TeacherMcpSlot()
{
	$max = (int) getenv( 'TEACHER_MCP_MAX_CONCURRENT' );

	if ( $max < 1 )
	{
		$max = 4;
	}

	$dir = sys_get_temp_dir();

	$deadline = microtime( true ) + 30;

	do
	{
		for ( $i = 0; $i < $max; $i++ )
		{
			$lock = @fopen( $dir . '/teacher-mcp-slot-' . $i . '.lock', 'c' );

			if ( ! $lock )
			{
				// No temporary folder: no limit.
				return true;
			}

			if ( flock( $lock, LOCK_EX | LOCK_NB ) )
			{
				return $lock;
			}

			fclose( $lock );
		}

		usleep( mt_rand( 50000, 120000 ) );
	}
	while ( microtime( true ) < $deadline );

	return false;
}

/**
 * After Warehouse.php: did RosarioSIS boot without printing anything?
 *
 * @return bool False on a database error.
 */
function TeacherMcpBootCheck()
{
	$output = ob_get_clean();

	if ( trim( (string) $output ) !== '' )
	{
		error_log( 'Teacher_MCP: Warehouse output: ' . mb_substr( strip_tags( $output ), 0, 500 ) );

		return false;
	}

	return true;
}

/**
 * Are the Teacher_MCP and Next plugins activated?
 *
 * @return bool
 */
function TeacherMcpActive()
{
	global $RosarioPlugins;

	return ! empty( $RosarioPlugins['Teacher_MCP'] )
		&& ! empty( $RosarioPlugins['Next'] );
}

/**
 * Public base URL of RosarioSIS: https://host, no trailing slash
 *
 * TEACHER_MCP_BASE_URL (constant or environment variable) when set, else from
 * the request. Behind a proxy that ends TLS (Dokploy, Traefik), X-Forwarded-Proto
 * tells the scheme.
 *
 * @return string
 */
function TeacherMcpBaseUrl()
{
	$base = defined( 'TEACHER_MCP_BASE_URL' ) ? TEACHER_MCP_BASE_URL : getenv( 'TEACHER_MCP_BASE_URL' );

	if ( $base )
	{
		return rtrim( (string) $base, '/' );
	}

	$https = ( ! empty( $_SERVER['HTTPS'] ) && $_SERVER['HTTPS'] !== 'off' )
		|| ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] )
			&& strtolower( trim( explode( ',', $_SERVER['HTTP_X_FORWARDED_PROTO'] )[0] ) ) === 'https' );

	$host = isset( $_SERVER['HTTP_HOST'] ) ? (string) $_SERVER['HTTP_HOST'] : 'localhost';

	if ( ! preg_match( '/^[A-Za-z0-9.-]+(:\d+)?$/', $host ) )
	{
		$host = 'localhost';
	}

	return ( $https ? 'https' : 'http' ) . '://' . $host;
}

/**
 * MCP server URL (the connector URL to paste in Claude)
 *
 * @return string
 */
function TeacherMcpServerUrl()
{
	return TeacherMcpBaseUrl() . '/plugins/Teacher_MCP/mcp.php';
}

/**
 * Protected resource metadata URL (RFC 9728), sent with every 401
 *
 * @return string
 */
function TeacherMcpResourceMetadataUrl()
{
	return TeacherMcpBaseUrl() . '/.well-known/oauth-protected-resource/plugins/Teacher_MCP/mcp.php';
}

/**
 * Create the plugin tables when missing (install.sql runs only on activation)
 */
function TeacherMcpInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('teacher_mcp_tokens') IS NOT NULL" ) )
	{
		DBQuery( file_get_contents( __DIR__ . '/../install.sql' ) );

		return;
	}

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('teacher_mcp_requests') IS NOT NULL" ) )
	{
		// Added in 1.6: request_id (safe retries). Every statement of install.sql can run again.
		DBQuery( file_get_contents( __DIR__ . '/../install.sql' ) );
	}

	// Added in 1.1 and 1.2: administrators' permissions (course requests, student profiles and grades, office absences);
	// in 1.5: messages.
	foreach ( array_merge( array_column( TeacherMcpOwnerPermissions(), 'column' ), [ 'CAN_MESSAGES' ] ) as $column )
	{
		$column = strtolower( $column );

		if ( ! DBGetOne( "SELECT 1 FROM information_schema.columns
			WHERE table_name='teacher_mcp_connectors' AND column_name='" . $column . "'" ) )
		{
			DBQuery( "ALTER TABLE teacher_mcp_connectors ADD COLUMN " . $column . " varchar(1)" );
		}
	}
}

/**
 * Administrators' permissions: their tools run as the connector's owner, not as a teacher
 *
 * column: connector column (Y when allowed). program: RosarioSIS program the owner
 * needs (use to read; edit too when write). label: shown to the owner.
 * what: "This connection is not allowed to ..." when off.
 *
 * @return array [ key => { column, payload, program, program_title, write, label, what } ]
 */
function TeacherMcpOwnerPermissions()
{
	return [
		'requests' => [
			'column' => 'CAN_REQUESTS',
			'payload' => 'canRequests',
			'program' => 'Scheduling/Requests.php',
			'program_title' => 'Scheduling > Requests',
			'write' => true,
			'label' => 'View and edit students\' course requests (Scheduling > Requests), as you',
			'short' => 'course requests',
			'what' => 'work with course requests',
		],
		'students' => [
			'column' => 'CAN_STUDENTS',
			'payload' => 'canStudents',
			'program' => 'Students/Student.php',
			'program_title' => 'Students > Student Info',
			'write' => false,
			'label' => 'View any student\'s profile, schedule, grades and graduation audit (Students > Student Info, Grades > Student Grades), as you',
			'short' => 'student profiles, grades and graduation',
			'what' => 'view student profiles, grades and graduation audits',
		],
		'office_attendance' => [
			'column' => 'CAN_OFFICE_ATTENDANCE',
			'payload' => 'canOfficeAttendance',
			'program' => 'Attendance/AddAbsences.php',
			'program_title' => 'Attendance > Add Absences',
			'write' => true,
			'label' => 'View any student\'s attendance and add office absences (Attendance > Add Absences), as you',
			'short' => 'office absences',
			'what' => 'add office absences',
		],
	];
}

/**
 * Administrators' permissions the connector has
 *
 * @param array $connector Connector.
 *
 * @return array [ key => permission ] (TeacherMcpOwnerPermissions())
 */
function TeacherMcpConnectorOwnerPermissions( $connector )
{
	return array_filter( TeacherMcpOwnerPermissions(), function( $permission ) use ( $connector )
	{
		return isset( $connector[ $permission['column'] ] ) && $connector[ $permission['column'] ] === 'Y';
	} );
}

/**
 * Random secret, URL safe
 *
 * @param string $prefix Prefix, tells what it is when seen in a log or a form.
 *
 * @return string
 */
function TeacherMcpRandom( $prefix )
{
	return $prefix . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
}

/**
 * Hash of a secret: only hashes are stored
 *
 * @param string $secret Secret.
 *
 * @return string SHA-256, hex.
 */
function TeacherMcpHash( $secret )
{
	return hash( 'sha256', (string) $secret );
}

/**
 * Connector by client ID or ID
 *
 * @param string $column CLIENT_ID or ID.
 * @param mixed  $value  Value.
 *
 * @return array|null Connector row, TEACHER_IDS as an array of ints.
 */
function TeacherMcpConnector( $column, $value )
{
	if ( $column === 'CLIENT_ID' && ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $value ) )
	{
		return null;
	}

	$row = DBGet( "SELECT ID,SYEAR,OWNER_STAFF_ID,TITLE,CLIENT_ID,CLIENT_SECRET_HASH,TEACHER_IDS,
		CAN_GRADES,CAN_ATTENDANCE,CAN_REQUESTS,CAN_STUDENTS,CAN_OFFICE_ATTENDANCE,CAN_MESSAGES,CREATED_AT,LAST_USED_AT
		FROM teacher_mcp_connectors
		WHERE " . ( $column === 'ID' ? "ID='" . (int) $value . "'" : "CLIENT_ID='" . $value . "'" ) );

	if ( ! $row )
	{
		return null;
	}

	$row = $row[1];

	$row['TEACHER_IDS'] = array_values( array_filter( array_map( 'intval', explode( ',', (string) $row['TEACHER_IDS'] ) ) ) );

	return $row;
}

/**
 * The connector's owner, when still allowed to use it
 *
 * The owner signs in to approve Claude. A teacher's connector acts for that
 * teacher only; an administrator's for the teachers picked. Connectors are for
 * one school year (staff IDs change at rollover).
 *
 * @param array $connector Connector.
 *
 * @return array|null Staff row: STAFF_ID, PROFILE, NAME, USERNAME.
 */
function TeacherMcpOwner( $connector )
{
	if ( (string) $connector['SYEAR'] !== (string) Config( 'SYEAR' ) )
	{
		return null;
	}

	$owner = DBGet( "SELECT STAFF_ID,PROFILE,USERNAME," . DisplayNameSQL() . " AS NAME
		FROM staff
		WHERE STAFF_ID='" . (int) $connector['OWNER_STAFF_ID'] . "'
		AND SYEAR='" . (int) $connector['SYEAR'] . "'" );

	if ( ! $owner )
	{
		return null;
	}

	$owner = $owner[1];

	if ( $owner['PROFILE'] === 'admin' )
	{
		return $owner;
	}

	if ( $owner['PROFILE'] === 'teacher'
		&& $connector['TEACHER_IDS'] === [ (int) $owner['STAFF_ID'] ] )
	{
		return $owner;
	}

	return null;
}

/**
 * Teachers a connector acts for, still teachers this school year
 *
 * @param array $connector Connector.
 *
 * @return array [ staff ID => name ]
 */
function TeacherMcpConnectorTeachers( $connector )
{
	if ( ! $connector['TEACHER_IDS'] )
	{
		return [];
	}

	$teachers_RET = DBGet( "SELECT STAFF_ID," . DisplayNameSQL() . " AS NAME
		FROM staff
		WHERE STAFF_ID IN (" . implode( ',', $connector['TEACHER_IDS'] ) . ")
		AND SYEAR='" . (int) $connector['SYEAR'] . "'
		AND PROFILE='teacher'
		ORDER BY LAST_NAME,FIRST_NAME" );

	$teachers = [];

	foreach ( (array) $teachers_RET as $teacher )
	{
		$teachers[ (int) $teacher['STAFF_ID'] ] = $teacher['NAME'];
	}

	return $teachers;
}

/**
 * Store a token (authorization code, access or refresh token)
 *
 * @param string $kind         code, access or refresh.
 * @param int    $connector_id Connector ID.
 * @param int    $seconds      Lifetime.
 * @param array  $extra        REDIRECT_URI, CODE_CHALLENGE (codes).
 *
 * @return string The token (only its hash is stored).
 */
function TeacherMcpTokenCreate( $kind, $connector_id, $seconds, $extra = [] )
{
	$prefixes = [ 'code' => 'tmc_', 'access' => 'tma_', 'refresh' => 'tmr_' ];

	$token = TeacherMcpRandom( $prefixes[ $kind ] );

	$columns = [
		'TOKEN_HASH' => TeacherMcpHash( $token ),
		'KIND' => $kind,
		'CONNECTOR_ID' => (int) $connector_id,
		'EXPIRES_AT' => date( 'Y-m-d H:i:s', time() + (int) $seconds ),
	];

	foreach ( $extra as $column => $value )
	{
		$columns[ $column ] = DBEscapeString( $value );
	}

	DBInsert( 'teacher_mcp_tokens', $columns );

	return $token;
}

/**
 * Find a token that is still valid
 *
 * @param string $kind  code, access or refresh.
 * @param string $token Token.
 *
 * @return array|null Token row.
 */
function TeacherMcpTokenFind( $kind, $token )
{
	if ( ! preg_match( '/^tm[car]_[A-Za-z0-9_-]{20,64}$/', (string) $token ) )
	{
		return null;
	}

	$row = DBGet( "SELECT TOKEN_HASH,KIND,CONNECTOR_ID,REDIRECT_URI,CODE_CHALLENGE,EXPIRES_AT
		FROM teacher_mcp_tokens
		WHERE TOKEN_HASH='" . TeacherMcpHash( $token ) . "'
		AND KIND='" . DBEscapeString( $kind ) . "'
		AND EXPIRES_AT>'" . date( 'Y-m-d H:i:s' ) . "'" );

	return $row ? $row[1] : null;
}

/**
 * Delete a token (codes and refresh tokens are used once)
 *
 * @param string $token_hash Token hash.
 */
function TeacherMcpTokenDelete( $token_hash )
{
	DBQuery( "DELETE FROM teacher_mcp_tokens
		WHERE TOKEN_HASH='" . DBEscapeString( $token_hash ) . "'" );
}

/**
 * Is this redirect URI one Claude uses?
 *
 * claude.ai and claude.com connector callbacks, and loopback addresses for
 * Claude Code and Claude Desktop (RFC 8252).
 *
 * @param string $uri Redirect URI.
 *
 * @return bool
 */
function TeacherMcpRedirectAllowed( $uri )
{
	if ( in_array( $uri, [
		'https://claude.ai/api/mcp/auth_callback',
		'https://claude.com/api/mcp/auth_callback',
	], true ) )
	{
		return true;
	}

	$parts = parse_url( (string) $uri );

	return $parts
		&& isset( $parts['scheme'], $parts['host'] )
		&& $parts['scheme'] === 'http'
		&& in_array( $parts['host'], [ 'localhost', '127.0.0.1', '[::1]' ], true )
		&& empty( $parts['user'] )
		&& empty( $parts['fragment'] );
}
