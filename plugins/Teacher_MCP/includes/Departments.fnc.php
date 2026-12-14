<?php
/**
 * Teacher MCP: staff departments (read only)
 *
 * Next's Departments page: the school's departments and sub-departments, their
 * members this school year and their leads. Runs as the connector's owner, who
 * must be an administrator allowed in Users > User Info or Scheduling > Courses
 * (as on the Next page). Every connector lists it: no connector permission.
 *
 * @package Teacher MCP plugin
 */

/**
 * Department tool definitions, merged into TeacherMcpTools()
 *
 * @return array
 */
function TeacherMcpDepartmentTools()
{
	return [
		'list_departments' => [
			'title' => 'List departments',
			'description' => 'The school\'s staff departments and sub-departments (Next > Departments) with their members this school year, ' .
				'leads first, and the staff in no department. Read only. Use it to see who fits what when scheduling, or who leads a department. ' .
				'Optional staff_id: only that person\'s departments.',
			'teacher' => false,
			'write' => null,
			'properties' => [
				'staff_id' => [ 'type' => 'integer', 'description' => 'Only the departments of this staff member (a teacher_id or staff ID).' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolDepartments',
		],
	];
}

/**
 * list_departments
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 *
 * @return array
 */
function TeacherMcpToolDepartments( $args, $connector )
{
	global $_ROSARIO;

	$_SESSION['STAFF_ID'] = (int) $connector['OWNER_STAFF_ID'];

	unset( $_ROSARIO['User'] );

	if ( User( 'PROFILE' ) !== 'admin' )
	{
		throw new TeacherMcpToolError( 'Only a connector made by an administrator can list departments.' );
	}

	NextApiEnsureContext();

	if ( ! UserSchool() )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner has no school this school year.' );
	}

	$can = _nextDeptCan();

	if ( ! $can['view'] )
	{
		throw new TeacherMcpToolError( 'The connector\'s owner is not allowed to view Users > User Info or Scheduling > Courses in RosarioSIS.' );
	}

	NextDeptInstall();

	$staff = [];

	foreach ( _nextDeptStaff() as $s )
	{
		$staff[ $s['staffId'] ] = $s;
	}

	$only = TeacherMcpArgInt( $args, 'staff_id' );

	if ( $only && ! isset( $staff[ $only ] ) )
	{
		throw new TeacherMcpToolError( 'Staff member ' . $only . ' is not a teacher or administrator of the school this school year.' );
	}

	$describe = function( $department ) use ( $staff )
	{
		$members = [];

		foreach ( $department['members'] as $member )
		{
			$s = isset( $staff[ $member['staffId'] ] ) ? $staff[ $member['staffId'] ] : null;

			$members[] = [
				'staff_id' => $member['staffId'],
				'name' => $s ? $s['firstName'] . ' ' . $s['lastName'] : null,
				'profile' => $s ? $s['profile'] : null,
				'lead' => $member['lead'],
			];
		}

		return [
			'department_id' => $department['id'],
			'title' => $department['title'],
			'members' => $members,
		];
	};

	$all = _nextDepartments();

	$out = [];
	$assigned = [];

	foreach ( $all as $department )
	{
		foreach ( $department['members'] as $member )
		{
			$assigned[ $member['staffId'] ] = true;
		}

		if ( $department['parentId'] )
		{
			continue;
		}

		$entry = $describe( $department );

		$entry['sub_departments'] = [];

		foreach ( $all as $sub )
		{
			if ( $sub['parentId'] === $department['id'] )
			{
				$entry['sub_departments'][] = $describe( $sub );
			}
		}

		$out[] = $entry;
	}

	if ( $only )
	{
		$mine = [];

		foreach ( $out as $entry )
		{
			$in = function( $d ) use ( $only )
			{
				return in_array( $only, array_column( $d['members'], 'staff_id' ), true );
			};

			$subs = array_values( array_filter( $entry['sub_departments'], $in ) );

			if ( $in( $entry ) || $subs )
			{
				$entry['sub_departments'] = $subs;
				$mine[] = $entry;
			}
		}

		$s = $staff[ $only ];

		return [
			'school_year' => UserSyear() . '-' . ( UserSyear() + 1 ),
			'staff' => [ 'staff_id' => $only, 'name' => $s['firstName'] . ' ' . $s['lastName'], 'profile' => $s['profile'] ],
			'departments' => $mine,
		];
	}

	$unassigned = [];

	foreach ( $staff as $staff_id => $s )
	{
		if ( empty( $assigned[ $staff_id ] ) )
		{
			$unassigned[] = [ 'staff_id' => $staff_id, 'name' => $s['firstName'] . ' ' . $s['lastName'], 'profile' => $s['profile'] ];
		}
	}

	return [
		'school_year' => UserSyear() . '-' . ( UserSyear() + 1 ),
		'departments' => $out,
		'not_in_a_department' => $unassigned,
	];
}
