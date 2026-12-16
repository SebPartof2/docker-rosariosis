<?php
/**
 * Next color theme, from the NEXT_THEME environment variable.
 *
 * Loaded by next/index.html as a blocking script, before the app paints, so the
 * sign-in page is themed too. Needs no session and loads nothing else.
 * Themes are defined in next/src/styles.css as :root[data-theme="..."].
 * Also points the theme-color and apple-touch-icon tags (next/index.html) at the
 * theme, for the installed app (see manifest.php).
 * Unset, the theme is blue in sports mode (NEXT_MODE=sports), else maroon.
 *
 * @package Next
 */

// Keep in step with manifest.php and the --bar colors in next/src/styles.css.
$colors = [ 'maroon' => '#7a1f2b', 'blue' => '#0f3d7a' ];

$theme = strtolower( trim( (string) getenv( 'NEXT_THEME' ) ) );

if ( ! isset( $colors[ $theme ] ) )
{
	$sports = strtolower( trim( (string) getenv( 'NEXT_MODE' ) ) ) === 'sports';

	$theme = $sports ? 'blue' : 'maroon';
}

header( 'Content-Type: text/javascript; charset=UTF-8' );
header( 'Cache-Control: no-cache' );
header( 'X-Content-Type-Options: nosniff' );

echo 'document.documentElement.dataset.theme=' . json_encode( $theme ) . ';' .
	'(function(c,i){' .
	'var m=document.querySelector(\'meta[name="theme-color"]\');if(m)m.content=c;' .
	'var l=document.querySelector(\'link[rel="apple-touch-icon"]\');if(l)l.href=i;' .
	'})(' . json_encode( $colors[ $theme ] ) . ',' . json_encode( '/next/icons/' . $theme . '-apple.png' ) . ');';
