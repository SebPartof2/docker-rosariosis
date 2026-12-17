<?php
/**
 * Staff departments and sub-departments, with leads
 *
 * Departments belong to the school; membership belongs to the school year,
 * because RosarioSIS gives staff new IDs at Rollover. The first time a year
 * with no members is opened, last year's members (and leads) are carried
 * forward through staff.ROLLOVER_ID.
 *
 * Section Planning and the Master Schedule show each teacher's departments
 * (NextAddDepartments), so it is easy to see who fits what.
 *
 * View: admins with access to Users > User Info or Scheduling > Courses.
 * Edit: edit rights to Users > User Info.
 *
 * @package Next
 */

/**
 * Create the tables on first use
 */
function NextDeptInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('next_department_staff') IS NOT NULL" ) )
	{
		DBQuery( file_get_contents( __DIR__ . '/../departments.sql' ) );
	}

	_nextDeptCarryForward();
}

/**
 * What the admin may do
 *
 * @return array { view, edit }
 */
function _nextDeptCan()
{
	$view = User( 'PROFILE' ) === 'admin'
		&& ( AllowUse( 'Users/User.php' ) || AllowUse( 'Scheduling/Courses.php' ) );

	return [
		'view' => $view,
		'edit' => $view && AllowEdit( 'Users/User.php' ),
	];
}

/**
 * Admins only; writes need edit rights to Users > User Info
 *
 * @param bool $edit Check edit rights.
 */
function NextDeptAllowed( $edit = false )
{
	$can = _nextDeptCan();

	if ( ! $can['view']
		|| ( $edit && ! $can['edit'] ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	NextDeptInstall();
}

/**
 * A year with no members yet: copy last year's, mapped to this year's staff IDs
 */
function _nextDeptCarryForward()
{
	DBQuery( _nextDeptCarryForwardSQL( UserSyear() ) );
}

/**
 * SQL: in a school year with no members yet (this school), copy the year before's,
 * mapped to that year's staff IDs (staff.ROLLOVER_ID)
 *
 * Also run by Roll new users (RollUsers.fnc.php) before it adds the users it
 * rolls to their departments, so they do not stop the rest from carrying forward.
 *
 * @param int $syear School year.
 *
 * @return string SQL.
 */
function _nextDeptCarryForwardSQL( $syear )
{
	$school_id = (int) UserSchool();
	$syear = (int) $syear;

	return "INSERT INTO next_department_staff (DEPARTMENT_ID,SYEAR,STAFF_ID,LEAD)
		SELECT ds.DEPARTMENT_ID,'" . $syear . "',s.STAFF_ID,ds.LEAD
		FROM next_department_staff ds
		JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
		JOIN staff s ON s.ROLLOVER_ID=ds.STAFF_ID AND s.SYEAR='" . $syear . "'
		WHERE d.SCHOOL_ID='" . $school_id . "'
		AND ds.SYEAR='" . ( $syear - 1 ) . "'
		AND NOT EXISTS(SELECT 1
			FROM next_department_staff ds2
			JOIN next_departments d2 ON d2.ID=ds2.DEPARTMENT_ID
			WHERE d2.SCHOOL_ID='" . $school_id . "'
			AND ds2.SYEAR='" . $syear . "')
		ON CONFLICT DO NOTHING;";
}

/**
 * Staff of the school year who can be in a department: admins and teachers
 *
 * @return array [ { staffId, firstName, lastName, profile } ]
 */
function _nextDeptStaff()
{
	$staff = DBGet( "SELECT STAFF_ID,FIRST_NAME,LAST_NAME,PROFILE
		FROM staff
		WHERE SYEAR='" . UserSyear() . "'
		AND PROFILE IN ('admin','teacher')
		AND (SCHOOLS IS NULL OR SCHOOLS='' OR position('," . UserSchool() . ",' IN SCHOOLS)>0)
		ORDER BY LAST_NAME,FIRST_NAME" );

	return array_map( function( $row )
	{
		return [
			'staffId' => (int) $row['STAFF_ID'],
			'firstName' => $row['FIRST_NAME'],
			'lastName' => $row['LAST_NAME'],
			'profile' => $row['PROFILE'],
		];
	}, array_values( (array) $staff ) );
}

/**
 * Departments of the school, with this year's members
 *
 * @return array [ { id, parentId, title, members: [ { staffId, lead } ] } ] Departments
 *               by title, each followed by its sub-departments by title.
 */
function _nextDepartments()
{
	$rows = DBGet( "SELECT d.ID,d.PARENT_ID,d.TITLE
		FROM next_departments d
		LEFT JOIN next_departments p ON p.ID=d.PARENT_ID
		WHERE d.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY LOWER(COALESCE(p.TITLE,d.TITLE)),COALESCE(p.ID,d.ID),d.PARENT_ID IS NOT NULL,LOWER(d.TITLE)" );

	$members = DBGet( "SELECT ds.DEPARTMENT_ID,ds.STAFF_ID,ds.LEAD
		FROM next_department_staff ds
		JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
		JOIN staff s ON s.STAFF_ID=ds.STAFF_ID
		WHERE d.SCHOOL_ID='" . UserSchool() . "'
		AND ds.SYEAR='" . UserSyear() . "'
		ORDER BY ds.LEAD DESC,s.LAST_NAME,s.FIRST_NAME" );

	$by_department = [];

	foreach ( (array) $members as $member )
	{
		$by_department[ (int) $member['DEPARTMENT_ID'] ][] = [
			'staffId' => (int) $member['STAFF_ID'],
			'lead' => $member['LEAD'] === 't' || $member['LEAD'] === true || $member['LEAD'] === '1',
		];
	}

	$out = [];

	foreach ( (array) $rows as $row )
	{
		$id = (int) $row['ID'];

		$out[] = [
			'id' => $id,
			'parentId' => $row['PARENT_ID'] ? (int) $row['PARENT_ID'] : null,
			'title' => $row['TITLE'],
			'members' => isset( $by_department[ $id ] ) ? $by_department[ $id ] : [],
		];
	}

	return $out;
}

/**
 * Departments page
 *
 * @return array { departments, staff, canEdit }
 */
function NextDepartmentsPage()
{
	NextDeptAllowed();

	$can = _nextDeptCan();

	return [
		'departments' => _nextDepartments(),
		'staff' => _nextDeptStaff(),
		'canEdit' => $can['edit'],
	];
}

/**
 * A department of this school, or a 400
 *
 * @param int $id Department ID.
 *
 * @return array DB row.
 */
function _nextDeptGet( $id )
{
	$row = DBGet( "SELECT ID,PARENT_ID,TITLE
		FROM next_departments
		WHERE ID='" . (int) $id . "'
		AND SCHOOL_ID='" . UserSchool() . "'" );

	if ( ! $row )
	{
		NextApiSend( 400, [ 'error' => 'bad_department' ] );
	}

	return $row[1];
}

/**
 * Create or rename a department or sub-department
 *
 * @param array $body { id?, parentId?, title } parentId only when creating.
 *
 * @return array Departments page.
 */
function NextDepartmentSave( $body )
{
	NextDeptAllowed( true );

	$title = isset( $body['title'] ) && is_string( $body['title'] ) ? trim( preg_replace( '/\s+/u', ' ', $body['title'] ) ) : '';

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'title_required' ] );
	}

	$title = mb_substr( $title, 0, 100 );

	$id = isset( $body['id'] ) ? (int) $body['id'] : 0;

	if ( $id )
	{
		_nextDeptGet( $id );

		DBQuery( "UPDATE next_departments
			SET TITLE='" . DBEscapeString( $title ) . "',UPDATED_AT=CURRENT_TIMESTAMP
			WHERE ID='" . $id . "'" );

		return NextDepartmentsPage();
	}

	$parent_id = isset( $body['parentId'] ) ? (int) $body['parentId'] : 0;

	if ( $parent_id )
	{
		$parent = _nextDeptGet( $parent_id );

		// One level: no sub-department of a sub-department.
		if ( $parent['PARENT_ID'] )
		{
			NextApiSend( 400, [ 'error' => 'bad_parent' ] );
		}
	}

	DBQuery( "INSERT INTO next_departments (SCHOOL_ID,PARENT_ID,TITLE)
		VALUES ('" . UserSchool() . "'," . ( $parent_id ? "'" . $parent_id . "'" : 'NULL' ) . ",'" . DBEscapeString( $title ) . "')" );

	return NextDepartmentsPage();
}

/**
 * Delete a department: its sub-departments and every year's members go too
 *
 * @param array $body { id }
 *
 * @return array Departments page.
 */
function NextDepartmentDelete( $body )
{
	NextDeptAllowed( true );

	$id = isset( $body['id'] ) ? (int) $body['id'] : 0;

	_nextDeptGet( $id );

	DBQuery( "DELETE FROM next_departments WHERE ID='" . $id . "'" );

	return NextDepartmentsPage();
}

/**
 * Add, update or remove a staff member of a department (this school year)
 *
 * @param array $body { departmentId, staffId, member: bool, lead: bool }
 *
 * @return array Departments page.
 */
function NextDepartmentMember( $body )
{
	NextDeptAllowed( true );

	$department_id = isset( $body['departmentId'] ) ? (int) $body['departmentId'] : 0;
	$staff_id = isset( $body['staffId'] ) ? (int) $body['staffId'] : 0;

	_nextDeptGet( $department_id );

	if ( ! in_array( $staff_id, array_column( _nextDeptStaff(), 'staffId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_staff' ] );
	}

	DBQuery( "DELETE FROM next_department_staff
		WHERE DEPARTMENT_ID='" . $department_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND STAFF_ID='" . $staff_id . "'" );

	if ( ! empty( $body['member'] ) )
	{
		DBQuery( "INSERT INTO next_department_staff (DEPARTMENT_ID,SYEAR,STAFF_ID,LEAD)
			VALUES ('" . $department_id . "','" . UserSyear() . "','" . $staff_id . "'," . ( empty( $body['lead'] ) ? 'false' : 'true' ) . ")" );
	}

	return NextDepartmentsPage();
}

/**
 * Add each staff member's departments of this school year
 *
 * @param array $staff Entries with staffId.
 *
 * @return array Same entries with departments: [ { id, title, parentTitle, lead } ],
 *               sub-departments and leads first.
 */
function NextAddDepartments( $staff )
{
	$ids = array_map( 'intval', array_column( $staff, 'staffId' ) );

	$by_staff = [];

	if ( $ids )
	{
		NextDeptInstall();

		$rows = DBGet( "SELECT ds.STAFF_ID,ds.LEAD,d.ID,d.PARENT_ID,d.TITLE,p.TITLE AS PARENT_TITLE
			FROM next_department_staff ds
			JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
			LEFT JOIN next_departments p ON p.ID=d.PARENT_ID
			WHERE d.SCHOOL_ID='" . UserSchool() . "'
			AND ds.SYEAR='" . UserSyear() . "'
			AND ds.STAFF_ID IN (" . implode( ',', $ids ) . ")
			ORDER BY ds.LEAD DESC,d.PARENT_ID IS NULL,LOWER(COALESCE(p.TITLE,d.TITLE)),LOWER(d.TITLE)" );

		foreach ( (array) $rows as $row )
		{
			$by_staff[ (int) $row['STAFF_ID'] ][] = [
				'id' => (int) $row['ID'],
				'title' => $row['TITLE'],
				'parentId' => $row['PARENT_ID'] ? (int) $row['PARENT_ID'] : null,
				'parentTitle' => $row['PARENT_TITLE'] ? $row['PARENT_TITLE'] : null,
				'lead' => $row['LEAD'] === 't' || $row['LEAD'] === true || $row['LEAD'] === '1',
			];
		}
	}

	foreach ( $staff as &$entry )
	{
		$entry['departments'] = isset( $by_staff[ $entry['staffId'] ] ) ? $by_staff[ $entry['staffId'] ] : [];
	}

	return $staff;
}

/**
 * Copy from last year: last year's members of this school's departments, each
 * mapped to this year's account (Rollover's ROLLOVER_ID link first, else the
 * same username): an admin or teacher of the school, as the Departments page lists
 *
 * @return array DB rows: DEPARTMENT_ID, LEAD, OLD_ID, NAME, USERNAME,
 *               DEPARTMENT, PARENT_TITLE, NEW_ID (empty: no account this year), HAS (already in).
 */
function _nextDeptCopyRows()
{
	$school_id = (int) UserSchool();
	$syear = (int) UserSyear();

	return DBGet( "SELECT ds.DEPARTMENT_ID,ds.LEAD,s0.STAFF_ID AS OLD_ID,
		CONCAT(s0.LAST_NAME,', ',s0.FIRST_NAME) AS NAME,s0.USERNAME,
		d.TITLE AS DEPARTMENT,p.TITLE AS PARENT_TITLE,
		n.STAFF_ID AS NEW_ID,
		CASE WHEN EXISTS(SELECT 1
			FROM next_department_staff x
			WHERE x.DEPARTMENT_ID=ds.DEPARTMENT_ID
			AND x.SYEAR='" . $syear . "'
			AND x.STAFF_ID=n.STAFF_ID) THEN 'Y' ELSE NULL END AS HAS
		FROM next_department_staff ds
		JOIN next_departments d ON d.ID=ds.DEPARTMENT_ID
		LEFT JOIN next_departments p ON p.ID=d.PARENT_ID
		JOIN staff s0 ON s0.STAFF_ID=ds.STAFF_ID AND s0.SYEAR=ds.SYEAR
		LEFT JOIN LATERAL (SELECT s1.STAFF_ID
			FROM staff s1
			WHERE s1.SYEAR='" . $syear . "'
			AND s1.PROFILE IN ('admin','teacher')
			AND (s1.SCHOOLS IS NULL OR s1.SCHOOLS='' OR position('," . $school_id . ",' IN s1.SCHOOLS)>0)
			AND (s1.ROLLOVER_ID=s0.STAFF_ID
				OR (COALESCE(s0.USERNAME,'')<>'' AND s1.USERNAME=s0.USERNAME))
			ORDER BY (s1.ROLLOVER_ID=s0.STAFF_ID) DESC NULLS LAST,s1.STAFF_ID
			LIMIT 1) n ON TRUE
		WHERE d.SCHOOL_ID='" . $school_id . "'
		AND ds.SYEAR='" . ( $syear - 1 ) . "'
		ORDER BY LOWER(COALESCE(p.TITLE,d.TITLE)),d.PARENT_ID IS NOT NULL,LOWER(d.TITLE),ds.LEAD DESC,s0.LAST_NAME,s0.FIRST_NAME" );
}

/**
 * SQL WHERE: this school's members this year whose account is not in this year
 * (left over when Rollover deleted and remade the year's accounts)
 *
 * @return string SQL.
 */
function _nextDeptOrphansWhere()
{
	return "SYEAR='" . UserSyear() . "'
		AND DEPARTMENT_ID IN (SELECT ID FROM next_departments WHERE SCHOOL_ID='" . UserSchool() . "')
		AND NOT EXISTS(SELECT 1
			FROM staff s
			WHERE s.STAFF_ID=next_department_staff.STAFF_ID
			AND s.SYEAR='" . UserSyear() . "')";
}

/**
 * Copy from last year: what it would do
 *
 * @return array { from, to, canEdit, add: [ { departmentId, department, staffId, name, lead } ],
 *               noAccount: [ { name, username, department } ], already, orphaned }
 */
function NextDeptCopyPreview()
{
	NextDeptAllowed();

	$can = _nextDeptCan();

	$add = $no_account = [];
	$already = 0;

	foreach ( (array) _nextDeptCopyRows() as $row )
	{
		if ( $row['PARENT_TITLE'] )
		{
			$row['DEPARTMENT'] = $row['PARENT_TITLE'] . ' › ' . $row['DEPARTMENT'];
		}

		if ( ! $row['NEW_ID'] )
		{
			$no_account[] = [
				'name' => $row['NAME'],
				'username' => (string) $row['USERNAME'],
				'department' => $row['DEPARTMENT'],
			];

			continue;
		}

		if ( $row['HAS'] )
		{
			$already++;

			continue;
		}

		$add[] = [
			'departmentId' => (int) $row['DEPARTMENT_ID'],
			'department' => $row['DEPARTMENT'],
			'staffId' => (int) $row['NEW_ID'],
			'name' => $row['NAME'],
			'lead' => $row['LEAD'] === 't' || $row['LEAD'] === true || $row['LEAD'] === '1',
		];
	}

	return [
		'from' => UserSyear() - 1,
		'to' => (int) UserSyear(),
		'canEdit' => $can['edit'],
		'add' => $add,
		'noAccount' => $no_account,
		'already' => $already,
		'orphaned' => (int) DBGetOne( "SELECT COUNT(*) FROM next_department_staff WHERE " . _nextDeptOrphansWhere() ),
	];
}

/**
 * Copy from last year: add everyone missing (with their lead), and clear members
 * whose account is not in this year. Members already in stay as they are.
 *
 * @return array { added, removed, page: Departments page }
 */
function NextDeptCopyApply()
{
	NextDeptAllowed( true );

	$preview = NextDeptCopyPreview();

	$sql = "DELETE FROM next_department_staff WHERE " . _nextDeptOrphansWhere() . ";";

	foreach ( $preview['add'] as $member )
	{
		$sql .= "INSERT INTO next_department_staff (DEPARTMENT_ID,SYEAR,STAFF_ID,LEAD)
			VALUES ('" . $member['departmentId'] . "','" . UserSyear() . "','" . $member['staffId'] . "'," . ( $member['lead'] ? 'true' : 'false' ) . ")
			ON CONFLICT DO NOTHING;";
	}

	DBQuery( $sql );

	return [
		'added' => count( $preview['add'] ),
		'removed' => $preview['orphaned'],
		'page' => NextDepartmentsPage(),
	];
}
