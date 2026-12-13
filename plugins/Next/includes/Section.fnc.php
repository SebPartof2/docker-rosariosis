<?php
/**
 * Section (course period) access for the teacher
 *
 * @package Next plugin
 */

/**
 * Load a section the current teacher teaches and make it the current course period
 *
 * Same check as SetUserCoursePeriod() (main or secondary teacher, current school
 * and year) without its hacking log, so a stale link gets a clean 404.
 * A secondary teacher then acts as the main teacher, as in TakeAttendance.php
 * and Grades.php (UserImpersonateTeacher()).
 *
 * @param int $course_period_id Course period ID.
 *
 * @return array Section row: COURSE_PERIOD_ID, TITLE, SHORT_NAME, ROOM, COURSE_ID,
 *               COURSE_TITLE, TEACHER_ID, DOES_ATTENDANCE, GRADE_SCALE_ID, CALENDAR_ID, MARKING_PERIOD_ID.
 */
function NextApiSection( $course_period_id )
{
	$staff_id = (int) User( 'STAFF_ID' );

	$section = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.TITLE,cp.SHORT_NAME,cp.ROOM,cp.COURSE_ID,
		c.TITLE AS COURSE_TITLE,cp.TEACHER_ID,cp.SECONDARY_TEACHER_ID,cp.DOES_ATTENDANCE,
		cp.GRADE_SCALE_ID,cp.CALENDAR_ID,cp.MARKING_PERIOD_ID
		FROM course_periods cp
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		WHERE cp.COURSE_PERIOD_ID='" . (int) $course_period_id . "'
		AND cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND (cp.TEACHER_ID='" . $staff_id . "' OR cp.SECONDARY_TEACHER_ID='" . $staff_id . "')" );

	if ( empty( $section ) )
	{
		NextApiSend( 404, [ 'error' => 'section_not_found' ] );
	}

	$section = $section[1];

	$section['COURSE_TITLE'] = ParseMLField( $section['COURSE_TITLE'] );

	$_SESSION['UserCoursePeriod'] = (int) $section['COURSE_PERIOD_ID'];

	$_SESSION['is_secondary_teacher'] = (int) $section['TEACHER_ID'] !== $staff_id;

	if ( $_SESSION['is_secondary_teacher'] )
	{
		UserImpersonateTeacher( $section['TEACHER_ID'] );
	}

	return $section;
}

/**
 * Section summary for responses
 *
 * @param array $section Section row from NextApiSection().
 *
 * @return array
 */
function NextApiSectionPayload( $section )
{
	return [
		'coursePeriodId' => (int) $section['COURSE_PERIOD_ID'],
		'title' => $section['TITLE'],
		'courseTitle' => $section['COURSE_TITLE'],
		'sectionCode' => $section['SHORT_NAME'],
		'room' => $section['ROOM'],
		'hasAttendance' => (string) $section['DOES_ATTENDANCE'] !== '',
		'hasGradebook' => (bool) $section['GRADE_SCALE_ID'],
	];
}

/**
 * JSON request body
 *
 * @return array
 */
function NextApiJsonBody()
{
	$body = json_decode( (string) file_get_contents( 'php://input' ), true );

	if ( ! is_array( $body ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_json' ] );
	}

	return $body;
}

/**
 * Text from the JSON body, ready for SQL, as RosarioSIS treats $_REQUEST
 *
 * RosarioSIS runs every request value through strip_tags() and DBEscapeString()
 * (Warehouse.php), and DBInsert() / DBUpdate() expect escaped values. A JSON
 * body skips that: every text value sent by Next must go through here.
 * Cut to length before escaping, so an escape sequence is never split.
 *
 * @param mixed $value Value.
 * @param int   $max   Maximum length (characters), 0 for none.
 *
 * @return string Escaped text.
 */
function NextApiText( $value, $max = 0 )
{
	$text = trim( strip_tags( is_scalar( $value ) ? (string) $value : '' ) );

	if ( $max )
	{
		$text = mb_substr( $text, 0, $max );
	}

	return DBEscapeString( $text );
}

/**
 * Roster: students of the current course period on a date, as RosarioSIS lists them
 *
 * @param string $date  ISO date.
 * @param array  $extra GetStuList() extra (optional).
 *
 * @return array
 */
function NextApiRoster( $date, $extra = [] )
{
	$extra['DATE'] = $date;

	$extra['SELECT'] = issetVal( $extra['SELECT'], '' ) .
		',s.LAST_NAME,s.FIRST_NAME,s.MIDDLE_NAME,s.NAME_SUFFIX,(SELECT SHORT_NAME FROM school_gradelevels WHERE ID=ssm.GRADE_ID) AS GRADE_SHORT';

	$extra['ORDER_BY'] = issetVal( $extra['ORDER_BY'], 'FULL_NAME' );

	$extra['functions'] = [];

	return GetStuList( $extra );
}
