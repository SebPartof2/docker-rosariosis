<?php
/**
 * Next API helpers: response, request, session context
 *
 * @package Next plugin
 */

/**
 * Send a JSON response and exit
 *
 * @param int   $status HTTP status code.
 * @param array $body   Response body.
 */
function NextApiSend( $status, $body )
{
	global $next_api_sent;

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
 * Make sure school, year and marking period are set in the session
 * RosarioSIS sets them from its side menu (Side.php); a teacher who opens Next
 * right after logging in may not have loaded it yet.
 */
function NextApiEnsureContext()
{
	if ( ! UserSyear() )
	{
		$_SESSION['UserSyear'] = Config( 'SYEAR' );
	}

	if ( ! UserSchool() )
	{
		$schools = trim( (string) User( 'SCHOOLS' ), ',' );

		$_SESSION['UserSchool'] = $schools !== '' ? (int) explode( ',', $schools )[0] : 0;
	}

	if ( ! UserMP() )
	{
		$_SESSION['UserMP'] = GetCurrentMP( 'QTR', DBDate(), false );
	}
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
