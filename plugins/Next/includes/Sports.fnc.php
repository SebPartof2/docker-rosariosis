<?php
/**
 * Sports mode: NEXT_MODE=sports, for a sports school's own instance
 *
 * The theme is blue by default in sports mode (theme.php).
 *
 * @package Next
 */

/**
 * Next mode, from the NEXT_MODE environment variable
 *
 * @return string sports|school
 */
function NextMode()
{
	return strtolower( trim( (string) getenv( 'NEXT_MODE' ) ) ) === 'sports' ? 'sports' : 'school';
}

/**
 * Sports mode is on
 *
 * @return bool
 */
function NextSportsMode()
{
	return NextMode() === 'sports';
}
