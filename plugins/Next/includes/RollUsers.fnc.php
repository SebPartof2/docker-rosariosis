<?php
/**
 * Roll new users (admin, Section Planning): users added after Rollover
 *
 * RosarioSIS's Rollover cannot roll users again once next year has courses
 * without rolling the courses again too, which deletes next year's sections,
 * course requests and assignments. This copies only the users of a school year
 * who have no account in the next one, as Rollover does (same columns, custom
 * fields, ROLLOVER_ID, permission exceptions, user settings, parent links), and
 * optionally their department memberships. Nothing else changes; no ID changes.
 *
 * It can also update next year's accounts of users changed since Rollover (name,
 * username, password, email, profile, schools), as Rollover's update step does.
 *
 * Years: from the selected year to the next one when it exists, else from the
 * year before to the selected one. Users are not per school (as in Rollover).
 *
 * View: admins with access to School > Rollover; roll: edit rights to it.
 *
 * @package Next
 */

/**
 * Admins with access to School > Rollover
 *
 * @param bool $edit Roll: needs edit rights.
 */
function _nextRollAllowed( $edit = false )
{
	if ( User( 'PROFILE' ) !== 'admin'
		|| ! AllowUse( 'School_Setup/Rollover.php' )
		|| ( $edit && ! AllowEdit( 'School_Setup/Rollover.php' ) ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}
}

/**
 * The two school years: from, to
 *
 * @return array|null [ from, to ] Null when neither the next year nor the year before exists.
 */
function _nextRollYears()
{
	$year = (int) UserSyear();

	$exists = function( $syear )
	{
		return (bool) DBGetOne( "SELECT 1 FROM schools
			WHERE ID='" . (int) UserSchool() . "'
			AND SYEAR='" . (int) $syear . "'" );
	};

	if ( $exists( $year + 1 ) )
	{
		return [ $year, $year + 1 ];
	}

	if ( $exists( $year - 1 ) )
	{
		return [ $year - 1, $year ];
	}

	return null;
}

/**
 * Columns updated by Rollover's update step, with labels
 *
 * @return array [ column => label ]
 */
function _nextRollUpdateColumns()
{
	return [
		'TITLE' => 'Title',
		'FIRST_NAME' => 'First name',
		'MIDDLE_NAME' => 'Middle name',
		'LAST_NAME' => 'Last name',
		'NAME_SUFFIX' => 'Suffix',
		'USERNAME' => 'Username',
		'PASSWORD' => 'Password',
		'EMAIL' => 'Email',
		'PROFILE' => 'Profile',
		'PROFILE_ID' => 'Permissions profile',
		'SCHOOLS' => 'Schools',
		'CURRENT_SCHOOL_ID' => 'Current school',
	];
}

/**
 * SQL: users of the from year with no account in the to year
 * (no ROLLOVER_ID link, no same username), as Rollover checks
 *
 * @param int $from From year.
 * @param int $to   To year.
 *
 * @return string WHERE condition on staff s.
 */
function _nextRollMissingSQL( $from, $to )
{
	return "s.SYEAR='" . (int) $from . "'
		AND NOT EXISTS(SELECT 1 FROM staff s2
			WHERE s2.SYEAR='" . (int) $to . "'
			AND s2.ROLLOVER_ID=s.STAFF_ID)
		AND NOT EXISTS(SELECT 1 FROM staff s3
			WHERE s3.SYEAR='" . (int) $to . "'
			AND s3.USERNAME=s.USERNAME)";
}

/**
 * Users to roll and users changed since Rollover
 *
 * @return array { from, to, canEdit, missing: [ { staffId, name, username, profile, departments } ], changed: [ { staffId, name, changes } ] }
 */
function NextRollUsers()
{
	_nextRollAllowed();

	$years = _nextRollYears();

	if ( ! $years )
	{
		return [ 'from' => null, 'to' => null, 'canEdit' => false, 'missing' => [], 'changed' => [] ];
	}

	list( $from, $to ) = $years;

	require_once __DIR__ . '/Departments.fnc.php';

	NextDeptInstall();

	$missing_RET = DBGet( "SELECT s.STAFF_ID,s.FIRST_NAME,s.LAST_NAME,s.USERNAME,s.PROFILE,
		(SELECT STRING_AGG(d.TITLE,', ' ORDER BY d.TITLE)
			FROM next_department_staff ds
			JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
			WHERE ds.STAFF_ID=s.STAFF_ID
			AND ds.SYEAR='" . $from . "') AS DEPARTMENTS
		FROM staff s
		WHERE " . _nextRollMissingSQL( $from, $to ) . "
		ORDER BY LOWER(s.LAST_NAME),LOWER(s.FIRST_NAME)" );

	$missing = [];

	foreach ( (array) $missing_RET as $row )
	{
		$missing[] = [
			'staffId' => (int) $row['STAFF_ID'],
			'name' => trim( $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'] ),
			'username' => $row['USERNAME'],
			'profile' => $row['PROFILE'],
			'departments' => (string) $row['DEPARTMENTS'],
		];
	}

	$columns = _nextRollUpdateColumns();

	$select = [];

	foreach ( array_keys( $columns ) as $column )
	{
		$select[] = 's.' . $column . ' AS FROM_' . $column . ',n.' . $column . ' AS TO_' . $column;
	}

	$changed_RET = DBGet( "SELECT s.STAFF_ID,s.FIRST_NAME,s.LAST_NAME," . implode( ',', $select ) . "
		FROM staff s
		JOIN staff n ON n.ROLLOVER_ID=s.STAFF_ID AND n.SYEAR='" . $to . "'
		WHERE s.SYEAR='" . $from . "'
		ORDER BY LOWER(s.LAST_NAME),LOWER(s.FIRST_NAME)" );

	$changed = [];

	foreach ( (array) $changed_RET as $row )
	{
		$changes = [];

		foreach ( $columns as $column => $label )
		{
			if ( (string) $row[ 'FROM_' . $column ] !== (string) $row[ 'TO_' . $column ] )
			{
				$changes[] = $label;
			}
		}

		if ( $changes )
		{
			$changed[] = [
				'staffId' => (int) $row['STAFF_ID'],
				'name' => trim( $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'] ),
				'changes' => $changes,
			];
		}
	}

	return [
		'from' => $from,
		'to' => $to,
		'canEdit' => AllowEdit( 'School_Setup/Rollover.php' ),
		'missing' => $missing,
		'changed' => $changed,
	];
}

/**
 * Roll the users picked, update the changed ones picked; all or nothing
 *
 * @param array $body { staffIds: from-year IDs to roll, updateIds: from-year IDs to update, departments: bool }.
 *
 * @return array { rolled, updated, departments } and NextRollUsers()
 */
function NextRollUsersApply( $body )
{
	_nextRollAllowed( true );

	$years = _nextRollYears();

	if ( ! $years )
	{
		NextApiSend( 409, [ 'error' => 'no_next_year' ] );
	}

	list( $from, $to ) = $years;

	$ids = function( $key ) use ( $body )
	{
		$list = isset( $body[ $key ] ) && is_array( $body[ $key ] ) ? $body[ $key ] : [];

		return array_values( array_unique( array_filter( array_map( 'intval', $list ) ) ) );
	};

	$roll_ids = $ids( 'staffIds' );
	$update_ids = $ids( 'updateIds' );

	if ( ! $roll_ids && ! $update_ids )
	{
		NextApiSend( 400, [ 'error' => 'nothing_picked' ] );
	}

	$sql = '';

	$rolled = 0;
	$updated = 0;

	if ( $roll_ids )
	{
		// Only those still missing (picked from a list that may be old).
		$roll_ids = array_map( 'intval', array_column( (array) DBGet( "SELECT s.STAFF_ID FROM staff s
			WHERE s.STAFF_ID IN (" . implode( ',', $roll_ids ) . ")
			AND " . _nextRollMissingSQL( $from, $to ) ), 'STAFF_ID' ) );

		$rolled = count( $roll_ids );
	}

	if ( $roll_ids )
	{
		$in = implode( ',', $roll_ids );

		$user_custom = '';

		foreach ( (array) DBGet( "SELECT ID FROM staff_fields" ) as $field )
		{
			if ( $field['ID'] === '200000000' )
			{
				// Email: in the EMAIL column (as Rollover).
				continue;
			}

			$user_custom .= ',CUSTOM_' . (int) $field['ID'];
		}

		// As Rollover's insert.
		$sql .= "INSERT INTO staff (SYEAR,CURRENT_SCHOOL_ID,TITLE,FIRST_NAME,
			LAST_NAME,MIDDLE_NAME,NAME_SUFFIX,USERNAME,PASSWORD,EMAIL,PROFILE,
			LAST_LOGIN,SCHOOLS,PROFILE_ID,ROLLOVER_ID" . $user_custom . ")
			SELECT '" . $to . "',CURRENT_SCHOOL_ID,TITLE,
			FIRST_NAME,LAST_NAME,MIDDLE_NAME,NAME_SUFFIX,USERNAME,PASSWORD,EMAIL,
			PROFILE,NULL,SCHOOLS,PROFILE_ID,STAFF_ID" . $user_custom . "
			FROM staff
			WHERE STAFF_ID IN (" . $in . ");";

		$new = "SELECT STAFF_ID,ROLLOVER_ID FROM staff WHERE SYEAR='" . $to . "' AND ROLLOVER_ID IN (" . $in . ")";

		$sql .= "INSERT INTO program_user_config (USER_ID,PROGRAM,TITLE,VALUE)
			SELECT n.STAFF_ID,puc.PROGRAM,puc.TITLE,puc.VALUE
			FROM (" . $new . ") n,program_user_config puc
			WHERE puc.USER_ID=n.ROLLOVER_ID;";

		$sql .= "INSERT INTO staff_exceptions (USER_ID,MODNAME,CAN_USE,CAN_EDIT)
			SELECT n.STAFF_ID,se.MODNAME,se.CAN_USE,se.CAN_EDIT
			FROM (" . $new . ") n,staff_exceptions se
			WHERE se.USER_ID=n.ROLLOVER_ID;";

		$sql .= "INSERT INTO students_join_users (STUDENT_ID,STAFF_ID)
			SELECT j.STUDENT_ID,n.STAFF_ID
			FROM (" . $new . ") n,students_join_users j
			WHERE j.STAFF_ID=n.ROLLOVER_ID;";

		if ( ! empty( $body['departments'] ) )
		{
			require_once __DIR__ . '/Departments.fnc.php';

			NextDeptInstall();

			// Next year's departments not filled yet: carry everyone forward first
			// (the users just rolled included), else adding these would stop it.
			$sql .= _nextDeptCarryForwardSQL( $to );

			$sql .= "INSERT INTO next_department_staff (DEPARTMENT_ID,SYEAR,STAFF_ID,LEAD)
				SELECT ds.DEPARTMENT_ID,'" . $to . "',n.STAFF_ID,ds.LEAD
				FROM (" . $new . ") n
				JOIN next_department_staff ds ON ds.STAFF_ID=n.ROLLOVER_ID AND ds.SYEAR='" . $from . "'
				ON CONFLICT DO NOTHING;";
		}
	}

	if ( $update_ids )
	{
		$set = [];

		foreach ( array_keys( _nextRollUpdateColumns() ) as $column )
		{
			$set[] = $column . '=s2.' . $column;
		}

		$updated = (int) DBGetOne( "SELECT COUNT(*) FROM staff
			WHERE SYEAR='" . $to . "'
			AND ROLLOVER_ID IN (" . implode( ',', $update_ids ) . ")" );

		// As Rollover's update step, for the users picked.
		$sql .= "UPDATE staff SET " . implode( ',', $set ) . "
			FROM (SELECT * FROM staff
				WHERE SYEAR='" . $from . "'
				AND STAFF_ID IN (" . implode( ',', $update_ids ) . ")) s2
			WHERE staff.SYEAR='" . $to . "'
			AND staff.ROLLOVER_ID=s2.STAFF_ID;";
	}

	if ( $sql )
	{
		// One query: PostgreSQL runs it as one transaction, all or nothing.
		DBQuery( $sql );
	}

	return [
		'rolled' => $rolled,
		'updated' => $updated,
	] + NextRollUsers();
}
