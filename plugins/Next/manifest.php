<?php
/**
 * Next web app manifest, so Next can be installed as an app (PWA).
 *
 * Linked from next/index.html. Served from PHP so the colors and icons follow
 * NEXT_THEME, like theme.php. Needs no session and loads nothing else.
 * Icons: next/public/icons/{theme}-{192,512}.png.
 *
 * @package Next
 */

// Keep in step with theme.php and the --bar colors in next/src/styles.css.
$colors = [ 'maroon' => '#7a1f2b', 'blue' => '#0f3d7a' ];

$theme = strtolower( trim( (string) getenv( 'NEXT_THEME' ) ) );

if ( ! isset( $colors[ $theme ] ) )
{
	$sports = strtolower( trim( (string) getenv( 'NEXT_MODE' ) ) ) === 'sports';

	$theme = $sports ? 'blue' : 'maroon';
}

$icons = [];

foreach ( [ 192, 512 ] as $size )
{
	foreach ( [ 'any', 'maskable' ] as $purpose )
	{
		$icons[] = [
			'src' => '/next/icons/' . $theme . '-' . $size . '.png',
			'sizes' => $size . 'x' . $size,
			'type' => 'image/png',
			'purpose' => $purpose,
		];
	}
}

header( 'Content-Type: application/manifest+json; charset=UTF-8' );
header( 'Cache-Control: no-cache' );
header( 'X-Content-Type-Options: nosniff' );

echo json_encode( [
	'id' => '/next/',
	'name' => 'Next',
	'short_name' => 'Next',
	'start_url' => '/next/',
	'scope' => '/next/',
	'display' => 'standalone',
	'background_color' => '#ffffff',
	'theme_color' => $colors[ $theme ],
	'icons' => $icons,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
