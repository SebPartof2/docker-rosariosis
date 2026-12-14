<?php
/**
 * Next color theme, from the NEXT_THEME environment variable.
 *
 * Loaded by next/index.html as a blocking script, before the app paints, so the
 * sign-in page is themed too. Needs no session and loads nothing else.
 * Themes are defined in next/src/styles.css as :root[data-theme="..."].
 * Unset, the theme is blue in sports mode (NEXT_MODE=sports), else maroon.
 *
 * @package Next
 */

$themes = [ 'maroon', 'blue' ];

$theme = strtolower( trim( (string) getenv( 'NEXT_THEME' ) ) );

if ( ! in_array( $theme, $themes, true ) )
{
	$sports = strtolower( trim( (string) getenv( 'NEXT_MODE' ) ) ) === 'sports';

	$theme = $sports ? 'blue' : 'maroon';
}

header( 'Content-Type: text/javascript; charset=UTF-8' );
header( 'Cache-Control: no-cache' );
header( 'X-Content-Type-Options: nosniff' );

echo 'document.documentElement.dataset.theme=' . json_encode( $theme ) . ';';
