<?php
/**
 * Assignment categories (types) and grade weighting, as RosarioSIS does them
 *
 * - Categories: modules/Grades/Assignments.php (title, sort order, color,
 *   percent of final grade; a category belongs to the teacher and the course;
 *   one with assignments can not be deleted). A percent change recalculates
 *   final grades when "Automatically save final grades" is on.
 * - Weighting: the teacher's "Weight grades" setting in Grades > Configuration
 *   (program_user_config Gradebook WEIGHT), for all of their sections. Not when
 *   administrators override teachers' gradebook configuration.
 *
 * Requires Gradebook.fnc.php and Section.fnc.php.
 *
 * @package Next plugin
 */

/**
 * Add or edit a category
 *
 * Body: { coursePeriodId, markingPeriodId, id (0: new), title, sortOrder, color, percent }
 * percent: 0-100, "" for none. sortOrder: whole number, "" for none. color: #rrggbb or "".
 *
 * @param array $body Request body.
 *
 * @return array { typeId, gradebook }
 */
function NextAssignmentTypeSave( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextGradebookSection( $course_period_id );

	if ( ! AllowUse( 'Grades/Assignments.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$mp_id = NextGradebookMP( (int) issetVal( $body['markingPeriodId'] ) );

	$type_id = (int) issetVal( $body['id'] );

	$current = $type_id ? _nextAssignmentTypeOwned( $section, $type_id ) : null;

	$title = NextApiText( issetVal( $body['title'], '' ), 100 );

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'title' ] );
	}

	$sort_order = trim( (string) issetVal( $body['sortOrder'], '' ) );

	if ( $sort_order !== ''
		&& ( ! preg_match( '/^-?\d{1,4}$/', $sort_order ) ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'sortOrder' ] );
	}

	$color = trim( (string) issetVal( $body['color'], '' ) );

	if ( $color !== ''
		&& ! preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'color' ] );
	}

	$percent = trim( (string) issetVal( $body['percent'], '' ) );

	if ( $percent !== '' )
	{
		// Up to 3 decimals: the column keeps 5 digits of the fraction.
		if ( ! preg_match( '/^\d{1,3}(\.\d{1,3})?$/', $percent )
			|| (float) $percent > 100 )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'percent' ] );
		}

		$percent = (string) round( (float) $percent / 100, 5 );
	}

	$columns = [
		'TITLE' => $title,
		'SORT_ORDER' => $sort_order,
		'COLOR' => $color,
		'FINAL_GRADE_PERCENT' => $percent,
	];

	if ( $current )
	{
		DBUpdate(
			'gradebook_assignment_types',
			$columns,
			[ 'ASSIGNMENT_TYPE_ID' => $type_id ]
		);

		$percent_changed = (string) $current['FINAL_GRADE_PERCENT'] === '' ?
			$percent !== '' :
			$percent === '' || abs( (float) $current['FINAL_GRADE_PERCENT'] - (float) $percent ) > 0.000001;

		$config = ProgramUserConfig( 'Gradebook' );

		if ( $percent_changed
			&& ! empty( $config['AUTO_SAVE_FINAL_GRADES'] ) )
		{
			// As Assignments.php on a "Percent of Final Grade" update.
			FinalGradesAllMPSave( UserCoursePeriod(), $mp_id );
		}
	}
	else
	{
		DBInsert(
			'gradebook_assignment_types',
			[
				'STAFF_ID' => User( 'STAFF_ID' ),
				'COURSE_ID' => (int) $section['COURSE_ID'],
				'CREATED_MP' => $mp_id,
			] + $columns
		);

		$type_id = (int) DBLastInsertID();
	}

	return [
		'typeId' => $type_id,
		'gradebook' => NextGradebook( $course_period_id, $mp_id ),
	];
}

/**
 * Delete a category without assignments (Assignments.php refuses the others)
 *
 * Body: { coursePeriodId, markingPeriodId, id }
 *
 * @param array $body Request body.
 *
 * @return array Fresh gradebook payload.
 */
function NextAssignmentTypeDelete( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextGradebookSection( $course_period_id );

	if ( ! AllowUse( 'Grades/Assignments.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	$mp_id = NextGradebookMP( (int) issetVal( $body['markingPeriodId'] ) );

	$type_id = (int) issetVal( $body['id'] );

	_nextAssignmentTypeOwned( $section, $type_id );

	if ( DBGetOne( "SELECT 1
		FROM gradebook_assignments
		WHERE ASSIGNMENT_TYPE_ID='" . $type_id . "'" ) )
	{
		NextApiSend( 409, [ 'error' => 'type_has_assignments' ] );
	}

	DBQuery( "DELETE FROM gradebook_assignment_types
		WHERE ASSIGNMENT_TYPE_ID='" . $type_id . "'" );

	return NextGradebook( $course_period_id, $mp_id );
}

/**
 * Turn "Weight grades" (by category) on or off: Grades > Configuration
 *
 * Body: { coursePeriodId, markingPeriodId, weighted }
 *
 * @param array $body Request body.
 *
 * @return array Fresh gradebook payload.
 */
function NextGradebookWeightSave( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	_nextGradebookSection( $course_period_id );

	if ( ! AllowUse( 'Grades/Configuration.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	if ( Config( 'GRADEBOOK_CONFIG_ADMIN_OVERRIDE' ) )
	{
		NextApiSend( 403, [ 'error' => 'config_admin_override' ] );
	}

	$mp_id = NextGradebookMP( (int) issetVal( $body['markingPeriodId'] ) );

	ProgramUserConfig( 'Gradebook', 0, [ 'WEIGHT' => empty( $body['weighted'] ) ? '' : 'Y' ] );

	return NextGradebook( $course_period_id, $mp_id );
}

/**
 * The teacher's category of the section's course (Assignments.php check)
 *
 * @param array $section Section row.
 * @param int   $type_id Assignment type ID.
 *
 * @return array Type row.
 */
function _nextAssignmentTypeOwned( $section, $type_id )
{
	$type = DBGet( "SELECT ASSIGNMENT_TYPE_ID,TITLE,FINAL_GRADE_PERCENT,SORT_ORDER,COLOR
		FROM gradebook_assignment_types
		WHERE ASSIGNMENT_TYPE_ID='" . (int) $type_id . "'
		AND STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND COURSE_ID='" . (int) $section['COURSE_ID'] . "'" );

	if ( ! $type )
	{
		NextApiSend( 404, [ 'error' => 'type_not_found' ] );
	}

	return $type[1];
}
