<?php
/**
 * Course Express functions, loaded on every page when the module is activated
 *
 * Rollover: the override sets belong to one school year. When the courses roll
 * (School > Rollover), copy the sets of the current school to the next school
 * year, with their courses, calendar, grading scale & attendance categories
 * mapped to the rolled records. Also map the Section Defaults IDs, which the
 * rollover copies as is in program_config.
 *
 * @package RosarioSIS
 * @subpackage modules
 */

add_action( 'School_Setup/Rollover.php|rollover_after', 'CourseExpressRolloverAfter' );

/**
 * Rollover After action hook
 *
 * Runs after the tables picked on the Rollover screen were rolled.
 * Only the current school, like the courses rollover.
 *
 * @return void
 */
function CourseExpressRolloverAfter()
{
	$tables = (array) issetVal( $_REQUEST['tables'], [] );

	$next_syear = UserSyear() + 1;

	if ( isset( $tables['courses'] ) )
	{
		CourseExpressRolloverOverrideSets( $next_syear );
	}

	if ( isset( $tables['courses'] )
		|| isset( $tables['program_config'] ) )
	{
		CourseExpressRolloverDefaults( $next_syear );
	}
}

/**
 * Map a previous year ID to the rolled record of the next school year
 *
 * @param string $table      Table: attendance_calendars, report_card_grade_scales
 *                           or attendance_code_categories.
 * @param string $id         Previous year ID.
 * @param int    $next_syear Next school year.
 *
 * @return string The next year ID, or the ID itself when it was not rolled.
 */
function _courseExpressRolloverID( $table, $id, $next_syear )
{
	static $maps = [];

	if ( (string) $id === '' || ! ctype_digit( (string) $id ) )
	{
		return (string) $id;
	}

	if ( ! isset( $maps[ $table ] ) )
	{
		$id_column = $table === 'attendance_calendars' ? 'CALENDAR_ID' : 'ID';

		$maps[ $table ] = [];

		$map_RET = DBGet( "SELECT " . $id_column . " AS ID,ROLLOVER_ID
			FROM " . DBEscapeIdentifier( $table ) . "
			WHERE SYEAR='" . (int) $next_syear . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND ROLLOVER_ID IS NOT NULL" );

		foreach ( (array) $map_RET as $row )
		{
			$maps[ $table ][ $row['ROLLOVER_ID'] ] = $row['ID'];
		}
	}

	return isset( $maps[ $table ][ $id ] ) ? (string) $maps[ $table ][ $id ] : (string) $id;
}

/**
 * Map the IDs of a settings row (override set or defaults)
 *
 * @param array $values     Settings `[ CALENDAR_ID, GRADE_SCALE_ID, DOES_ATTENDANCE ]`.
 * @param int   $next_syear Next school year.
 *
 * @return array The settings, mapped.
 */
function _courseExpressRolloverSettings( $values, $next_syear )
{
	if ( isset( $values['CALENDAR_ID'] ) )
	{
		$values['CALENDAR_ID'] = _courseExpressRolloverID(
			'attendance_calendars',
			$values['CALENDAR_ID'],
			$next_syear
		);
	}

	if ( isset( $values['GRADE_SCALE_ID'] ) )
	{
		$values['GRADE_SCALE_ID'] = _courseExpressRolloverID(
			'report_card_grade_scales',
			$values['GRADE_SCALE_ID'],
			$next_syear
		);
	}

	if ( isset( $values['DOES_ATTENDANCE'] )
		&& (string) $values['DOES_ATTENDANCE'] !== '' )
	{
		// Comma wrapped: ",0,3,". 0 is the default category, which never rolls.
		$categories = [];

		foreach ( array_filter( explode( ',', $values['DOES_ATTENDANCE'] ), 'strlen' ) as $category_id )
		{
			$categories[] = $category_id === '0' ?
				'0' :
				_courseExpressRolloverID( 'attendance_code_categories', $category_id, $next_syear );
		}

		$values['DOES_ATTENDANCE'] = $categories ? ',' . implode( ',', $categories ) . ',' : '';
	}

	return $values;
}

/**
 * Copy the override sets of the current school year to the next one
 *
 * A set whose title already exists next year is not duplicated: its settings
 * are kept (IDs mapped) and its rolled courses are added to it. Course links
 * to courses which no longer exist next year (deleted by a new courses
 * rollover) are removed. Running the rollover again is therefore safe.
 *
 * @param int $next_syear Next school year.
 *
 * @return void
 */
function CourseExpressRolloverOverrideSets( $next_syear )
{
	$sets_RET = DBGet( "SELECT ID,TITLE,SORT_ORDER,OVERRIDDEN,
		TOTAL_SEATS,DAYS,DOES_ATTENDANCE,CALENDAR_ID,GRADE_SCALE_ID,
		DOES_CLASS_RANK,DOES_HONOR_ROLL
		FROM course_express_override_sets
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY ID" );

	if ( ! $sets_RET )
	{
		return;
	}

	$next_sets = [];

	$next_RET = DBGet( "SELECT ID,TITLE,OVERRIDDEN,DOES_ATTENDANCE,CALENDAR_ID,GRADE_SCALE_ID
		FROM course_express_override_sets
		WHERE SYEAR='" . (int) $next_syear . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY ID" );

	foreach ( (array) $next_RET as $next_set )
	{
		if ( ! isset( $next_sets[ $next_set['TITLE'] ] ) )
		{
			$next_sets[ $next_set['TITLE'] ] = $next_set;
		}
	}

	$setting_columns = [
		'TOTAL_SEATS', 'DAYS', 'DOES_ATTENDANCE', 'CALENDAR_ID', 'GRADE_SCALE_ID',
		'DOES_CLASS_RANK', 'DOES_HONOR_ROLL',
	];

	foreach ( (array) $sets_RET as $set )
	{
		if ( isset( $next_sets[ $set['TITLE'] ] ) )
		{
			// Already rolled (or created next year): keep its settings, map stale IDs.
			$next_set = $next_sets[ $set['TITLE'] ];

			$next_set_id = (int) $next_set['ID'];

			$mapped = _courseExpressRolloverSettings( $next_set, $next_syear );

			$update = [];

			foreach ( [ 'DOES_ATTENDANCE', 'CALENDAR_ID', 'GRADE_SCALE_ID' ] as $column )
			{
				if ( (string) $mapped[ $column ] !== (string) $next_set[ $column ] )
				{
					$update[ $column ] = DBEscapeString( $mapped[ $column ] );
				}
			}

			if ( $update )
			{
				DBUpdate( 'course_express_override_sets', $update, [ 'ID' => $next_set_id ] );
			}
		}
		else
		{
			$mapped = _courseExpressRolloverSettings( $set, $next_syear );

			$columns = [
				'SYEAR' => (int) $next_syear,
				'SCHOOL_ID' => UserSchool(),
				'TITLE' => DBEscapeString( $set['TITLE'] ),
				'SORT_ORDER' => $set['SORT_ORDER'],
				'OVERRIDDEN' => DBEscapeString( $set['OVERRIDDEN'] ),
			];

			foreach ( $setting_columns as $column )
			{
				$columns[ $column ] = DBEscapeString( (string) $mapped[ $column ] );
			}

			$next_set_id = (int) DBInsert( 'course_express_override_sets', $columns, 'id' );

			if ( ! $next_set_id )
			{
				continue;
			}
		}

		// Links to courses which no longer exist next year.
		DBQuery( "DELETE FROM course_express_override_courses
			WHERE SET_ID='" . $next_set_id . "'
			AND COURSE_ID NOT IN(SELECT COURSE_ID
				FROM courses
				WHERE SYEAR='" . (int) $next_syear . "'
				AND SCHOOL_ID='" . UserSchool() . "')" );

		// The rolled courses of the set.
		DBQuery( "INSERT INTO course_express_override_courses (SET_ID,COURSE_ID)
			SELECT DISTINCT " . $next_set_id . ",c.COURSE_ID
			FROM course_express_override_courses sc,courses c
			WHERE sc.SET_ID='" . (int) $set['ID'] . "'
			AND c.ROLLOVER_ID=sc.COURSE_ID
			AND c.SYEAR='" . (int) $next_syear . "'
			AND c.SCHOOL_ID='" . UserSchool() . "'
			AND NOT EXISTS(SELECT 1
				FROM course_express_override_courses sc2
				WHERE sc2.SET_ID='" . $next_set_id . "'
				AND sc2.COURSE_ID=c.COURSE_ID)" );
	}
}

/**
 * Map the Section Defaults IDs of the next school year
 *
 * The rollover copies program_config as is: the calendar, grading scale &
 * attendance category IDs still name the previous year records.
 *
 * @param int $next_syear Next school year.
 *
 * @return void
 */
function CourseExpressRolloverDefaults( $next_syear )
{
	$titles = [
		'SECTION_CALENDAR_ID' => 'CALENDAR_ID',
		'SECTION_GRADE_SCALE_ID' => 'GRADE_SCALE_ID',
		'SECTION_DOES_ATTENDANCE' => 'DOES_ATTENDANCE',
	];

	$config_RET = DBGet( "SELECT TITLE,VALUE
		FROM program_config
		WHERE SYEAR='" . (int) $next_syear . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND PROGRAM='course_express'
		AND TITLE IN('" . implode( "','", array_keys( $titles ) ) . "')" );

	foreach ( (array) $config_RET as $config )
	{
		$setting = $titles[ $config['TITLE'] ];

		$mapped = _courseExpressRolloverSettings( [ $setting => (string) $config['VALUE'] ], $next_syear );

		if ( $mapped[ $setting ] === (string) $config['VALUE'] )
		{
			continue;
		}

		DBQuery( "UPDATE program_config
			SET VALUE='" . DBEscapeString( $mapped[ $setting ] ) . "'
			WHERE SYEAR='" . (int) $next_syear . "'
			AND SCHOOL_ID='" . UserSchool() . "'
			AND PROGRAM='course_express'
			AND TITLE='" . $config['TITLE'] . "'" );
	}
}
