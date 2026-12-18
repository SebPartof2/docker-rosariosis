<?php
/**
 * Next API helpers: response, request, session context
 *
 * @package Next plugin
 */

/**
 * An API error, thrown in place of the error response when another endpoint
 * calls the Next functions (Teacher_MCP plugin: $next_api_throw = true)
 */
class NextApiError extends Exception
{
	/** @var int HTTP status. */
	public $status;

	/** @var array Response body: error code and details. */
	public $body;

	public function __construct( $status, $body )
	{
		$this->status = (int) $status;
		$this->body = (array) $body;

		parent::__construct( (string) issetVal( $this->body['error'], 'error' ) );
	}
}

/**
 * Start a save's transaction, unless a batch already holds one
 *
 * A batch (Teacher MCP save_sections) sets $next_api_batch_trans and runs
 * several saves in its own transaction: theirs must not commit it early.
 */
function NextTransStart()
{
	if ( empty( $GLOBALS['next_api_batch_trans'] ) )
	{
		db_trans_start();
	}
}

/**
 * Commit a save's transaction, unless a batch holds it
 */
function NextTransCommit()
{
	if ( empty( $GLOBALS['next_api_batch_trans'] ) )
	{
		db_trans_commit();
	}
}

/**
 * Send a JSON response and exit
 *
 * When $next_api_throw is set, an error (status 400 and up) is thrown as a
 * NextApiError instead, so the caller can answer in its own format.
 *
 * @param int   $status HTTP status code.
 * @param array $body   Response body.
 */
function NextApiSend( $status, $body )
{
	global $next_api_sent,
		$next_api_throw;

	if ( ! empty( $next_api_throw )
		&& $status >= 400 )
	{
		throw new NextApiError( $status, $body );
	}

	$next_api_sent = true;

	// Drop anything RosarioSIS printed (notices, HTML): it would corrupt the JSON.
	while ( ob_get_level() )
	{
		ob_end_clean();
	}

	http_response_code( $status );

	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: no-store' );
	header( 'X-Content-Type-Options: nosniff' );

	echo json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

	exit;
}

/**
 * Check the CSRF token of a write request
 * Same token as RosarioSIS ($_SESSION['token']), sent in the X-CSRF-Token header.
 */
function NextApiCheckCsrf()
{
	$token = isset( $_SERVER['HTTP_X_CSRF_TOKEN'] ) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : '';

	if ( empty( $_SESSION['token'] )
		|| ! hash_equals( (string) $_SESSION['token'], $token ) )
	{
		NextApiSend( 403, [ 'error' => 'bad_csrf_token' ] );
	}
}

/**
 * Date request parameter, defaults to the (sim) date
 *
 * @param string $name Parameter name.
 *
 * @return string ISO date.
 */
function NextApiDateParam( $name )
{
	if ( ! isset( $_GET[ $name ] ) || $_GET[ $name ] === '' )
	{
		return DBDate();
	}

	$date = (string) $_GET[ $name ];

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	return $date;
}

/**
 * Is the value a valid ISO date (YYYY-MM-DD)?
 *
 * @param string $date Value.
 *
 * @return bool
 */
function NextApiIsDate( $date )
{
	return is_string( $date )
		&& preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m )
		&& checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
}

/**
 * Integer request parameter
 *
 * @param string $name Parameter name.
 *
 * @return int 0 when missing.
 */
function NextApiIntParam( $name )
{
	return isset( $_GET[ $name ] ) ? (int) $_GET[ $name ] : 0;
}

/**
 * Answer with a JSON error when RosarioSIS stops the request on its own
 * (database error: db_show_error() prints HTML then exits).
 */
function NextApiShutdown()
{
	global $next_api_sent;

	if ( ! empty( $next_api_sent ) )
	{
		return;
	}

	$output = '';

	while ( ob_get_level() )
	{
		$output .= ob_get_clean();
	}

	if ( $output !== '' )
	{
		error_log( 'Next API: stopped with output: ' . mb_substr( strip_tags( $output ), 0, 500 ) );
	}

	if ( ! headers_sent() )
	{
		http_response_code( 500 );

		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
	}

	echo json_encode( [ 'error' => 'server_error' ] );
}

/**
 * School year, school and quarter of the session, set as RosarioSIS's side menu
 * (Side.php) sets them, so Next works right after sign-in without a classic
 * page being loaded first:
 * - school year: Config SYEAR;
 * - school: the user's current school (staff.CURRENT_SCHOOL_ID) when allowed,
 *   else the first allowed school by title; an empty SCHOOLS means every school.
 *   Saved back to CURRENT_SCHOOL_ID, as Side.php does;
 * - quarter: kept when it is one of the school's quarters, else today's, else
 *   the first one.
 * Values left by an earlier account in the same browser session are checked too.
 */
function NextApiEnsureContext()
{
	if ( ! UserSyear() )
	{
		$_SESSION['UserSyear'] = Config( 'SYEAR' );
	}

	$schools = array_values( array_filter( array_map( 'intval', explode( ',', (string) User( 'SCHOOLS' ) ) ) ) );

	$allowed_sql = $schools ? " AND ID IN (" . implode( ',', $schools ) . ")" : '';

	$school_ok = UserSchool() && DBGetOne( "SELECT 1
		FROM schools
		WHERE ID='" . (int) UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'" . $allowed_sql );

	if ( ! $school_ok )
	{
		$current = (int) User( 'CURRENT_SCHOOL_ID' );

		$school = $current ? DBGetOne( "SELECT ID
			FROM schools
			WHERE ID='" . $current . "'
			AND SYEAR='" . UserSyear() . "'" . $allowed_sql ) : false;

		if ( ! $school )
		{
			$school = DBGetOne( "SELECT ID
				FROM schools
				WHERE SYEAR='" . UserSyear() . "'" . $allowed_sql . "
				ORDER BY TITLE
				LIMIT 1" );
		}

		$_SESSION['UserSchool'] = $school ? (string) $school : null;

		// The quarter belongs to the old school.
		unset( $_SESSION['UserMP'], $_SESSION['UserCoursePeriod'] );

		if ( $school
			&& (int) $school !== $current )
		{
			DBQuery( "UPDATE staff
				SET CURRENT_SCHOOL_ID='" . (int) $school . "'
				WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'" );
		}
	}

	if ( ! UserSchool() )
	{
		return;
	}

	$qtrs = DBGet( "SELECT MARKING_PERIOD_ID,START_DATE,END_DATE
		FROM school_marking_periods
		WHERE MP='QTR'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,START_DATE" );

	$qtr_ids = array_column( $qtrs, 'MARKING_PERIOD_ID' );

	if ( ! UserMP()
		|| ! in_array( (string) UserMP(), array_map( 'strval', $qtr_ids ), true ) )
	{
		// Today's quarter; in a past year its last quarter, else its first.
		// Not GetCurrentMP(): it keeps its first answer for the whole request (school year switch).
		$mp = $qtr_ids ? ( DBDate() > max( array_column( $qtrs, 'END_DATE' ) ) ? end( $qtr_ids ) : $qtr_ids[0] ) : null;

		foreach ( $qtrs as $qtr )
		{
			if ( DBDate() >= $qtr['START_DATE'] && DBDate() <= $qtr['END_DATE'] )
			{
				$mp = $qtr['MARKING_PERIOD_ID'];
			}
		}

		$_SESSION['UserMP'] = $mp;
	}
}

/**
 * School years the user can switch to, latest first: the years of the current
 * school where the user has an account (same username), as the classic menu lists them
 *
 * @return int[]
 */
function NextApiYears()
{
	if ( ! UserSchool() )
	{
		return [ (int) UserSyear() ];
	}

	$years = array_map( 'intval', array_column( (array) DBGet( "SELECT DISTINCT sy.SYEAR
		FROM schools sy,staff s
		WHERE sy.ID='" . UserSchool() . "'
		AND s.SYEAR=sy.SYEAR
		AND (s.SCHOOLS IS NULL OR position(CONCAT(',', sy.ID, ',') IN s.SCHOOLS)>0)
		AND s.USERNAME=(SELECT USERNAME
			FROM staff
			WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "')
		ORDER BY sy.SYEAR DESC" ), 'SYEAR' ) );

	return $years ? $years : [ (int) UserSyear() ];
}

/**
 * Switch school year, as the classic menu does (Side.php): the session is shared,
 * so RosarioSIS switches too. User() then reads the user's account of that year.
 * The quarter, section and selected user belong to the old year.
 *
 * @param array $body { syear }
 *
 * @return array NextApiSession()
 */
function NextApiSwitchYear( $body )
{
	global $_ROSARIO;

	$syear = (int) issetVal( $body['syear'], 0 );

	if ( ! in_array( $syear, NextApiYears(), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'syear' ] );
	}

	if ( $syear !== (int) UserSyear() )
	{
		$_SESSION['UserSyear'] = (string) $syear;

		unset( $_SESSION['UserMP'], $_SESSION['UserCoursePeriod'], $_SESSION['staff_id'], $_ROSARIO['User'] );

		NextApiEnsureContext();

		error_log( 'Next API: ' . User( 'USERNAME' ) . ' switched to school year ' . $syear );
	}

	return NextApiSession();
}

/**
 * Session payload: who is logged in, the context, the date and the CSRF token
 *
 * @return array
 */
function NextApiSession()
{
	$school = DBGet( "SELECT ID,TITLE,SHORT_NAME
		FROM schools
		WHERE ID='" . UserSchool() . "'
		AND SYEAR='" . UserSyear() . "'" );

	$mp = UserMP() ? DBGet( "SELECT MARKING_PERIOD_ID,TITLE,SHORT_NAME,START_DATE,END_DATE
		FROM school_marking_periods
		WHERE MARKING_PERIOD_ID='" . (int) UserMP() . "'" ) : [];

	return [
		'user' => [
			'staffId' => (int) User( 'STAFF_ID' ),
			'name' => User( 'NAME' ),
			'profile' => User( 'PROFILE' ),
		] + NextApiProfile(),
		'school' => $school ? [
			'id' => (int) $school[1]['ID'],
			'title' => $school[1]['TITLE'],
			'shortName' => $school[1]['SHORT_NAME'],
		] : null,
		'syear' => (int) UserSyear(),
		// School years the user can open (classic menu), and the default one (School > Configuration).
		'years' => NextApiYears(),
		'currentSyear' => (int) Config( 'SYEAR' ),
		'markingPeriod' => $mp ? [
			'id' => (int) $mp[1]['MARKING_PERIOD_ID'],
			'title' => $mp[1]['TITLE'],
			'shortName' => $mp[1]['SHORT_NAME'],
			'startDate' => $mp[1]['START_DATE'],
			'endDate' => $mp[1]['END_DATE'],
		] : null,
		// DBDate() is the sim date when one is set.
		'today' => DBDate(),
		'csrfToken' => $_SESSION['token'],
		// Password step still to do after sign-in, or null (FirstLogin.fnc.php).
		'firstLogin' => function_exists( 'NextFirstLoginPending' ) ? NextFirstLoginPending() : null,
		// Claude connectors page: the Teacher_MCP plugin is activated.
		'mcp' => ! empty( $GLOBALS['RosarioPlugins']['Teacher_MCP'] ),
		// NEXT_MODE environment variable: school or sports (Sports.fnc.php).
		'mode' => function_exists( 'NextMode' ) ? NextMode() : 'school',
	];
}

/**
 * Profile of the logged in user, for the header
 * Same photo as Users > User Info (this year's folder, else last year's under the rollover ID).
 *
 * @return array
 */
function NextApiProfile()
{
	global $UserPicturesPath;

	$staff = DBGet( "SELECT STAFF_ID,TITLE,FIRST_NAME,LAST_NAME,MIDDLE_NAME,NAME_SUFFIX,USERNAME,EMAIL,
		LAST_LOGIN,ROLLOVER_ID,
		(SELECT TITLE FROM user_profiles WHERE ID=staff.PROFILE_ID) AS PROFILE_TITLE
		FROM staff
		WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'" );

	$staff = $staff[1];

	$photos = glob( $UserPicturesPath . UserSyear() . '/' . (int) $staff['STAFF_ID'] . '.*jpg' ) ?: [];

	if ( ! $photos && $staff['ROLLOVER_ID'] )
	{
		$photos = glob( $UserPicturesPath . ( UserSyear() - 1 ) . '/' . (int) $staff['ROLLOVER_ID'] . '.*jpg' ) ?: [];
	}

	$photo = end( $photos );

	$sections = (int) DBGetOne( "SELECT COUNT(1)
		FROM course_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND (TEACHER_ID='" . (int) $staff['STAFF_ID'] . "' OR SECONDARY_TEACHER_ID='" . (int) $staff['STAFF_ID'] . "')" );

	return [
		'title' => $staff['TITLE'],
		'firstName' => $staff['FIRST_NAME'],
		'lastName' => $staff['LAST_NAME'],
		'username' => $staff['USERNAME'],
		'email' => $staff['EMAIL'],
		'profileTitle' => $staff['PROFILE_TITLE'] ? ParseMLField( $staff['PROFILE_TITLE'] ) : null,
		'photo' => $photo ? '/' . ltrim( $photo, './' ) : null,
		'lastLogin' => $staff['LAST_LOGIN'],
		'sections' => $sections,
	];
}
