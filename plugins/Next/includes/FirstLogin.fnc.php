<?php
/**
 * First login: the password step RosarioSIS asks for after sign-in
 * (index.php?modfunc=first-login), done from Next.
 *
 * RosarioSIS shows it when FORCE_PASSWORD_CHANGE_ON_FIRST_LOGIN is on and the
 * user never signed in, and to the admin (staff 1) until the installation is
 * confirmed (Config LOGIN = No). Until it is done, LAST_LOGIN stays empty and
 * Next answers every other action with 403 first_login_required.
 *
 * @package Next plugin
 */

require_once 'ProgramFunctions/FirstLogin.fnc.php';

/**
 * Pending first login step, or null.
 *
 * @return array|null mode (password|after_install), minStrength, userInputs.
 */
function NextFirstLoginPending()
{
	if ( ! HasFirstLoginForm() )
	{
		return null;
	}

	return [
		'mode' => Config( 'LOGIN' ) === 'No' && User( 'STAFF_ID' ) === '1' ? 'after_install' : 'password',
		// zxcvbn score (0-4) the new password needs, as PasswordInput() asks.
		'minStrength' => (int) Config( 'PASSWORD_STRENGTH' ),
		// Words the password must not be built on (zxcvbn user inputs).
		'userInputs' => array_values( array_filter( [
			Config( 'NAME' ),
			User( 'USERNAME' ),
			User( 'EMAIL' ),
		] ) ),
	];
}

/**
 * Save the new password and finish the first login, like DoFirstLoginForm().
 *
 * The password is hashed as sent: RosarioSIS checks the login against the raw
 * POST value, not the escaped $_REQUEST one.
 *
 * @param array $body JSON body: password.
 *
 * @return array Session payload.
 */
function NextFirstLoginSave( $body )
{
	if ( ! HasFirstLoginForm() )
	{
		NextApiSend( 409, [ 'error' => 'not_first_login' ] );
	}

	$password = isset( $body['password'] ) && is_string( $body['password'] ) ? $body['password'] : '';

	if ( trim( $password ) === ''
		|| mb_strlen( $password ) > 128 )
	{
		NextApiSend( 400, [ 'error' => 'bad_password' ] );
	}

	if ( mb_strtolower( $password ) === mb_strtolower( User( 'USERNAME' ) ) )
	{
		NextApiSend( 400, [ 'error' => 'password_is_username' ] );
	}

	$hash = encrypt_password( $password );

	unset( $password, $body['password'] );

	DBQuery( "UPDATE staff
		SET PASSWORD='" . DBEscapeString( $hash ) . "',LAST_LOGIN=CURRENT_TIMESTAMP,FAILED_LOGIN=NULL
		WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND SYEAR='" . UserSyear() . "'" );

	if ( Config( 'LOGIN' ) === 'No' )
	{
		// Installation confirmed.
		Config( 'LOGIN', 'Yes' );
	}

	// This session is no longer a first login (classic screens included).
	$_SESSION['LAST_LOGIN'] = DBGetOne( "SELECT LAST_LOGIN
		FROM staff
		WHERE STAFF_ID='" . User( 'STAFF_ID' ) . "'" );

	return NextApiSession();
}
