<?php
/**
 * Next: student interventions
 *
 * Administrators open an intervention for a student (start date, case manager),
 * add intervenists and close or reopen it. The team: the case manager, the
 * intervenists and the student's teachers (current classes, main or secondary
 * teacher). Team members see the intervention, write in its log (notes are never
 * edited) and, case manager and intervenists only, keep its accommodations.
 * A closed intervention is read-only until an administrator reopens it.
 *
 * The page also shows the student's Program and Position (student fields of
 * those names), Dorm and DA (course and teacher of the Advisory period, ADV),
 * Ohana (teacher of period O) and the grades of each class.
 *
 * Used by api.php (admins and teachers) and the Teacher MCP plugin (teachers).
 *
 * @package Next plugin
 */

/**
 * Create the tables on first use
 */
function NextInterventionInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('next_intervention_reads') IS NOT NULL" ) )
	{
		DBQuery( file_get_contents( __DIR__ . '/../interventions.sql' ) );
	}
}

/**
 * Administrator who may see and manage every intervention of the school
 *
 * @return bool
 */
function _nextIvAdmin()
{
	return User( 'PROFILE' ) === 'admin' && AllowUse( 'Students/Student.php' );
}

/**
 * Teachers or administrators only; an administrator needs Students > Student Info
 */
function _nextIvAllowed()
{
	if ( User( 'PROFILE' ) === 'admin' && ! _nextIvAdmin() )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	NextInterventionInstall();
}

/**
 * The student's current classes (today), with their periods
 *
 * @param int $student_id Student ID.
 *
 * @return array [ { coursePeriodId, courseTitle, subject, teacherId, secondaryTeacherId,
 *                   periods: [ { shortName, title } ], periodSort } ] By period.
 */
function _nextIvClasses( $student_id )
{
	$rows = DBGet( "SELECT cp.COURSE_PERIOD_ID,cp.TEACHER_ID,cp.SECONDARY_TEACHER_ID,
		c.TITLE AS COURSE_TITLE,cs.TITLE AS SUBJECT_TITLE,
		sp.SHORT_NAME AS PERIOD_SHORT,sp.TITLE AS PERIOD_TITLE,sp.SORT_ORDER
		FROM schedule s
		JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
		JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		LEFT JOIN course_period_school_periods cpsp ON cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		LEFT JOIN school_periods sp ON sp.PERIOD_ID=cpsp.PERIOD_ID
		WHERE s.STUDENT_ID='" . (int) $student_id . "'
		AND s.SYEAR='" . UserSyear() . "'
		AND s.SCHOOL_ID='" . UserSchool() . "'
		AND s.START_DATE<='" . DBDate() . "'
		AND (s.END_DATE IS NULL OR s.END_DATE>='" . DBDate() . "')
		AND EXISTS(SELECT 1 FROM school_marking_periods mp
			WHERE mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
			AND mp.START_DATE<='" . DBDate() . "'
			AND mp.END_DATE>='" . DBDate() . "')
		ORDER BY sp.SORT_ORDER IS NULL,sp.SORT_ORDER,c.TITLE" );

	$classes = [];

	foreach ( (array) $rows as $row )
	{
		$cp_id = (int) $row['COURSE_PERIOD_ID'];

		if ( ! isset( $classes[ $cp_id ] ) )
		{
			$classes[ $cp_id ] = [
				'coursePeriodId' => $cp_id,
				'courseTitle' => ParseMLField( $row['COURSE_TITLE'] ),
				'subject' => ParseMLField( (string) $row['SUBJECT_TITLE'] ),
				'teacherId' => (int) $row['TEACHER_ID'],
				'secondaryTeacherId' => (int) $row['SECONDARY_TEACHER_ID'],
				'periods' => [],
			];
		}

		if ( $row['PERIOD_TITLE'] !== null )
		{
			$classes[ $cp_id ]['periods'][] = [
				'shortName' => (string) ( $row['PERIOD_SHORT'] ?: $row['PERIOD_TITLE'] ),
				'title' => (string) $row['PERIOD_TITLE'],
			];
		}
	}

	return array_values( $classes );
}

/**
 * The class meeting in the Advisory period (ADV), or in period O (Ohana)
 *
 * @param array  $classes _nextIvClasses().
 * @param string $which   'adv' or 'ohana'.
 *
 * @return array|null Class.
 */
function _nextIvPeriodClass( $classes, $which )
{
	foreach ( $classes as $class )
	{
		foreach ( $class['periods'] as $period )
		{
			$short = mb_strtolower( trim( $period['shortName'] ) );

			$title = mb_strtolower( trim( $period['title'] ) );

			if ( $which === 'adv' ?
				$short === 'adv' || $title === 'advisory' :
				$short === 'o' || $title === 'o' || $title === 'ohana' )
			{
				return $class;
			}
		}
	}

	return null;
}

/**
 * Staff names
 *
 * @param int[] $staff_ids Staff IDs.
 *
 * @return array [ staff ID => [ firstName, lastName, name ] ]
 */
function _nextIvStaff( $staff_ids )
{
	$ids = array_filter( array_unique( array_map( 'intval', $staff_ids ) ) );

	if ( ! $ids )
	{
		return [];
	}

	$staff = [];

	foreach ( (array) DBGet( "SELECT STAFF_ID,FIRST_NAME,LAST_NAME
		FROM staff
		WHERE STAFF_ID IN (" . implode( ',', $ids ) . ")" ) as $row )
	{
		$staff[ (int) $row['STAFF_ID'] ] = [
			'firstName' => $row['FIRST_NAME'],
			'lastName' => $row['LAST_NAME'],
			'name' => trim( $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'] ),
		];
	}

	return $staff;
}

/**
 * Intervention of the school year, else 404
 *
 * @param int $id Intervention ID.
 *
 * @return array Row.
 */
function _nextIvRow( $id )
{
	$row = $id ? DBGet( "SELECT i.*,s.FIRST_NAME,s.LAST_NAME,s.MIDDLE_NAME
		FROM next_interventions i
		JOIN students s ON s.STUDENT_ID=i.STUDENT_ID
		WHERE i.ID='" . (int) $id . "'
		AND i.SYEAR='" . UserSyear() . "'
		AND i.SCHOOL_ID='" . UserSchool() . "'" ) : [];

	if ( ! $row )
	{
		NextApiSend( 404, [ 'error' => 'intervention_not_found' ] );
	}

	return $row[1];
}

/**
 * The team: case manager, intervenists and the student's teachers
 *
 * @param array $iv      Intervention row.
 * @param array $classes _nextIvClasses().
 *
 * @return array [ staff ID => { caseManager, intervenist, addedAt, addedBy, classes: [ { period, courseTitle, adv, ohana } ] } ]
 */
function _nextIvTeam( $iv, $classes )
{
	$team = [];

	$member = function( $staff_id ) use ( &$team )
	{
		if ( ! isset( $team[ $staff_id ] ) )
		{
			$team[ $staff_id ] = [
				'caseManager' => false,
				'intervenist' => false,
				'addedAt' => null,
				'addedBy' => null,
				'classes' => [],
			];
		}
	};

	$case_manager = (int) $iv['CASE_MANAGER_ID'];

	$member( $case_manager );

	$team[ $case_manager ]['caseManager'] = true;

	foreach ( (array) DBGet( "SELECT STAFF_ID,ADDED_BY,ADDED_AT
		FROM next_intervention_staff
		WHERE INTERVENTION_ID='" . (int) $iv['ID'] . "'
		ORDER BY ADDED_AT,STAFF_ID" ) as $row )
	{
		$staff_id = (int) $row['STAFF_ID'];

		$member( $staff_id );

		$team[ $staff_id ]['intervenist'] = true;
		$team[ $staff_id ]['addedAt'] = $row['ADDED_AT'];
		$team[ $staff_id ]['addedBy'] = (int) $row['ADDED_BY'];
	}

	$adv = _nextIvPeriodClass( $classes, 'adv' );

	$ohana = _nextIvPeriodClass( $classes, 'ohana' );

	foreach ( $classes as $class )
	{
		foreach ( [ $class['teacherId'], $class['secondaryTeacherId'] ] as $staff_id )
		{
			if ( ! $staff_id )
			{
				continue;
			}

			$member( $staff_id );

			$team[ $staff_id ]['classes'][] = [
				'coursePeriodId' => $class['coursePeriodId'],
				'period' => $class['periods'] ? $class['periods'][0]['shortName'] : '',
				'courseTitle' => $class['courseTitle'],
				'adv' => $adv && $adv['coursePeriodId'] === $class['coursePeriodId'],
				'ohana' => $ohana && $ohana['coursePeriodId'] === $class['coursePeriodId'],
			];
		}
	}

	return $team;
}

/**
 * Role of a team member, in a word or two: for the log and the team list
 *
 * @param array|null $member Team member, null when not on the team (an administrator).
 *
 * @return string
 */
function _nextIvRole( $member )
{
	if ( ! $member )
	{
		return 'Admin';
	}

	if ( $member['caseManager'] )
	{
		return 'Case manager';
	}

	if ( $member['intervenist'] )
	{
		return 'Intervenist';
	}

	foreach ( $member['classes'] as $class )
	{
		if ( $class['adv'] )
		{
			return 'DA';
		}
	}

	foreach ( $member['classes'] as $class )
	{
		if ( $class['ohana'] )
		{
			return 'Ohana';
		}
	}

	return $member['classes'] ? $member['classes'][0]['courseTitle'] : '';
}

/**
 * The intervention, if the user may open it; else 404 (teachers not on the team
 * do not learn it exists)
 *
 * @param int    $id   Intervention ID.
 * @param string $need 'view', 'note' (open), 'accommodations' (open; case manager,
 *                     intervenist or admin) or 'manage' (admin).
 *
 * @return array [ row, classes, team, admin ]
 */
function _nextIvRequire( $id, $need = 'view' )
{
	_nextIvAllowed();

	$iv = _nextIvRow( $id );

	$classes = _nextIvClasses( $iv['STUDENT_ID'] );

	$team = _nextIvTeam( $iv, $classes );

	$admin = _nextIvAdmin();

	$me = isset( $team[ (int) User( 'STAFF_ID' ) ] ) ? $team[ (int) User( 'STAFF_ID' ) ] : null;

	if ( ! $admin && ! $me )
	{
		NextApiSend( 404, [ 'error' => 'intervention_not_found' ] );
	}

	if ( $need === 'manage' && ! $admin )
	{
		NextApiSend( 403, [ 'error' => 'admins_only' ] );
	}

	if ( ( $need === 'note' || $need === 'accommodations' ) && $iv['STATUS'] !== 'open' )
	{
		NextApiSend( 409, [ 'error' => 'intervention_closed' ] );
	}

	if ( $need === 'accommodations'
		&& ! $admin
		&& ! $me['caseManager']
		&& ! $me['intervenist'] )
	{
		NextApiSend( 403, [ 'error' => 'accommodations_not_allowed' ] );
	}

	return [ $iv, $classes, $team, $admin ];
}

/**
 * Value of the student field titled Program or Position
 *
 * @param array  $student students row.
 * @param string $title   Field title.
 *
 * @return string|null
 */
function _nextIvField( $student, $title )
{
	static $fields = null;

	if ( $fields === null )
	{
		$fields = [];

		foreach ( (array) DBGet( "SELECT ID,TYPE,TITLE,SELECT_OPTIONS
			FROM custom_fields
			ORDER BY SORT_ORDER IS NULL,SORT_ORDER,ID" ) as $field )
		{
			$key = mb_strtolower( trim( ParseMLField( $field['TITLE'] ) ) );

			if ( ! isset( $fields[ $key ] ) )
			{
				$fields[ $key ] = $field;
			}
		}
	}

	$key = mb_strtolower( $title );

	if ( ! isset( $fields[ $key ] ) )
	{
		return null;
	}

	$value = issetVal( $student[ 'CUSTOM_' . (int) $fields[ $key ]['ID'] ] );

	return _nextAdminFieldValue( $fields[ $key ], $value );
}

/**
 * SQL condition (alias i): the user is on the intervention's team, as case
 * manager, intervenist or teacher of one of the student's current classes
 *
 * @return string
 */
function _nextIvMineWhere()
{
	$me = (int) User( 'STAFF_ID' );

	return "(i.CASE_MANAGER_ID='" . $me . "'
		OR EXISTS(SELECT 1 FROM next_intervention_staff ist WHERE ist.INTERVENTION_ID=i.ID AND ist.STAFF_ID='" . $me . "')
		OR EXISTS(SELECT 1 FROM schedule sch
			JOIN course_periods cp ON cp.COURSE_PERIOD_ID=sch.COURSE_PERIOD_ID
			JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
			WHERE sch.STUDENT_ID=i.STUDENT_ID
			AND sch.SYEAR=i.SYEAR
			AND sch.SCHOOL_ID=i.SCHOOL_ID
			AND sch.START_DATE<='" . DBDate() . "'
			AND (sch.END_DATE IS NULL OR sch.END_DATE>='" . DBDate() . "')
			AND mp.START_DATE<='" . DBDate() . "' AND mp.END_DATE>='" . DBDate() . "'
			AND (cp.TEACHER_ID='" . $me . "' OR cp.SECONDARY_TEACHER_ID='" . $me . "')))";
}

/**
 * SQL: unread log notes of intervention i for the user (written by others since
 * they last opened it)
 *
 * @return string
 */
function _nextIvUnreadSql()
{
	$me = (int) User( 'STAFF_ID' );

	return "(SELECT COUNT(1) FROM next_intervention_notes n
		WHERE n.INTERVENTION_ID=i.ID
		AND n.STAFF_ID<>'" . $me . "'
		AND n.CREATED_AT>COALESCE((SELECT r.READ_AT FROM next_intervention_reads r
			WHERE r.INTERVENTION_ID=i.ID AND r.STAFF_ID='" . $me . "'),'-infinity'::timestamp))";
}

/**
 * Unread log notes in the user's open interventions (all open ones for
 * administrators): the red badge in Next's menu
 *
 * @return int
 */
function NextInterventionUnread()
{
	if ( User( 'PROFILE' ) === 'admin' ? ! _nextIvAdmin() : User( 'PROFILE' ) !== 'teacher' )
	{
		return 0;
	}

	NextInterventionInstall();

	return (int) DBGetOne( "SELECT COALESCE(SUM(" . _nextIvUnreadSql() . "),0)
		FROM next_interventions i
		WHERE i.SYEAR='" . UserSyear() . "'
		AND i.SCHOOL_ID='" . UserSchool() . "'
		AND i.STATUS='open'" .
		( _nextIvAdmin() ? '' : ' AND ' . _nextIvMineWhere() ) );
}

/**
 * The user has read the intervention's log
 *
 * @param int $id Intervention ID.
 */
function _nextIvMarkRead( $id )
{
	DBQuery( "INSERT INTO next_intervention_reads (INTERVENTION_ID,STAFF_ID,READ_AT)
		VALUES ('" . (int) $id . "','" . (int) User( 'STAFF_ID' ) . "',CURRENT_TIMESTAMP)
		ON CONFLICT (INTERVENTION_ID,STAFF_ID) DO UPDATE SET READ_AT=CURRENT_TIMESTAMP" );
}

/**
 * Interventions the user can see: all of the school year's for administrators,
 * those whose team they are on for teachers
 *
 * @param string $status open, closed or all.
 * @param string $query  Student name or ID.
 *
 * @return array { interventions, canManage, staff (admins: case manager / intervenist choices) }
 */
function NextInterventions( $status = 'open', $query = '' )
{
	_nextIvAllowed();

	$admin = _nextIvAdmin();

	$where = '';

	if ( $status === 'open' || $status === 'closed' )
	{
		$where .= " AND i.STATUS='" . $status . "'";
	}

	$query = trim( (string) $query );

	if ( $query !== '' )
	{
		if ( ctype_digit( $query ) )
		{
			$where .= " AND i.STUDENT_ID='" . (int) $query . "'";
		}
		else
		{
			foreach ( preg_split( '/[\s,]+/', mb_strtolower( mb_substr( $query, 0, 100 ) ) ) as $word )
			{
				$word = DBEscapeString( addcslashes( $word, '%_\\' ) );

				$where .= " AND (LOWER(s.FIRST_NAME) LIKE '%" . $word . "%' OR LOWER(s.LAST_NAME) LIKE '%" . $word . "%')";
			}
		}
	}

	if ( ! $admin )
	{
		$where .= ' AND ' . _nextIvMineWhere();
	}

	$rows = DBGet( "SELECT i.ID,i.STUDENT_ID,i.START_DATE,i.STATUS,i.CASE_MANAGER_ID,i.CLOSED_AT,
		s.FIRST_NAME,s.LAST_NAME,
		(SELECT sg.SHORT_NAME FROM student_enrollment se
			JOIN school_gradelevels sg ON sg.ID=se.GRADE_ID
			WHERE se.STUDENT_ID=i.STUDENT_ID AND se.SYEAR=i.SYEAR AND se.SCHOOL_ID=i.SCHOOL_ID
			ORDER BY se.START_DATE DESC LIMIT 1) AS GRADE,
		(SELECT COUNT(1) FROM next_intervention_notes n WHERE n.INTERVENTION_ID=i.ID) AS NOTES,
		(SELECT COUNT(1) FROM next_intervention_staff ist WHERE ist.INTERVENTION_ID=i.ID) AS INTERVENISTS,
		ln.CREATED_AT AS LAST_NOTE_AT,ln.STAFF_ID AS LAST_NOTE_BY,
		" . _nextIvUnreadSql() . " AS UNREAD
		FROM next_interventions i
		JOIN students s ON s.STUDENT_ID=i.STUDENT_ID
		LEFT JOIN LATERAL (SELECT n.CREATED_AT,n.STAFF_ID FROM next_intervention_notes n
			WHERE n.INTERVENTION_ID=i.ID ORDER BY n.CREATED_AT DESC,n.ID DESC LIMIT 1) ln ON TRUE
		WHERE i.SYEAR='" . UserSyear() . "'
		AND i.SCHOOL_ID='" . UserSchool() . "'" . $where . "
		ORDER BY i.STATUS='closed',COALESCE(ln.CREATED_AT,i.CREATED_AT) DESC,i.ID DESC
		LIMIT 500" );

	$staff = _nextIvStaff( array_merge(
		array_column( (array) $rows, 'CASE_MANAGER_ID' ),
		array_column( (array) $rows, 'LAST_NOTE_BY' )
	) );

	$name = function( $staff_id ) use ( $staff )
	{
		return isset( $staff[ (int) $staff_id ] ) ? $staff[ (int) $staff_id ]['name'] : null;
	};

	return [
		'canManage' => $admin,
		'staff' => $admin ? _nextDeptStaff() : [],
		'today' => DBDate(),
		'interventions' => array_values( array_map( function( $row ) use ( $name )
		{
			return [
				'id' => (int) $row['ID'],
				'studentId' => (int) $row['STUDENT_ID'],
				'name' => $row['LAST_NAME'] . ', ' . $row['FIRST_NAME'],
				'grade' => (string) $row['GRADE'],
				'startDate' => $row['START_DATE'],
				'status' => $row['STATUS'],
				'closedAt' => $row['CLOSED_AT'],
				'caseManager' => $name( $row['CASE_MANAGER_ID'] ),
				'intervenists' => (int) $row['INTERVENISTS'],
				'notes' => (int) $row['NOTES'],
				'lastNoteAt' => $row['LAST_NOTE_AT'],
				'lastNoteBy' => $row['LAST_NOTE_BY'] ? $name( $row['LAST_NOTE_BY'] ) : null,
				'unread' => (int) $row['UNREAD'],
			];
		}, (array) $rows ) ),
	];
}

/**
 * Staff member of the school year (admin or teacher), else 400
 *
 * @param int $staff_id Staff ID.
 *
 * @return int Staff ID.
 */
function _nextIvStaffMember( $staff_id )
{
	foreach ( _nextDeptStaff() as $staff )
	{
		if ( $staff['staffId'] === (int) $staff_id )
		{
			return (int) $staff_id;
		}
	}

	NextApiSend( 400, [ 'error' => 'bad_staff' ] );
}

/**
 * The student's open intervention, if any
 *
 * @param int $student_id Student ID.
 * @param int $except     Intervention ID to leave out.
 *
 * @return int Intervention ID, 0 for none.
 */
function _nextIvOpenFor( $student_id, $except = 0 )
{
	return (int) DBGetOne( "SELECT ID FROM next_interventions
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STATUS='open'
		AND ID<>'" . (int) $except . "'
		LIMIT 1" );
}

/**
 * Open an intervention (admins)
 *
 * @param array $body { studentId, startDate, caseManagerId }
 *
 * @return array { id }
 */
function NextInterventionCreate( $body )
{
	_nextIvAllowed();

	if ( ! _nextIvAdmin() )
	{
		NextApiSend( 403, [ 'error' => 'admins_only' ] );
	}

	// Enrolled in the school this school year, else 404.
	$student = _nextAdminStudentRow( (int) issetVal( $body['studentId'], 0 ) );

	$date = (string) issetVal( $body['startDate'], '' );

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	$case_manager = _nextIvStaffMember( (int) issetVal( $body['caseManagerId'], 0 ) );

	$open = _nextIvOpenFor( $student['STUDENT_ID'] );

	if ( $open )
	{
		NextApiSend( 409, [ 'error' => 'already_open', 'id' => $open ] );
	}

	$id = DBInsert( 'next_interventions', [
		'SYEAR' => UserSyear(),
		'SCHOOL_ID' => UserSchool(),
		'STUDENT_ID' => (int) $student['STUDENT_ID'],
		'START_DATE' => $date,
		'CASE_MANAGER_ID' => $case_manager,
		'STATUS' => 'open',
		'CREATED_BY' => (int) User( 'STAFF_ID' ),
	], 'id' );

	return [ 'id' => (int) $id ];
}

/**
 * One intervention: student, placement, team, accommodations and log
 *
 * @param int  $id        Intervention ID.
 * @param bool $mark_read The user reads it: its log notes are no longer unread.
 *
 * @return array
 */
function NextIntervention( $id, $mark_read = false )
{
	list( $iv, $classes, $team, $admin ) = _nextIvRequire( $id );

	if ( $mark_read )
	{
		_nextIvMarkRead( $iv['ID'] );
	}

	$student = DBGet( "SELECT s.*,
		(SELECT sg.SHORT_NAME FROM student_enrollment se
			JOIN school_gradelevels sg ON sg.ID=se.GRADE_ID
			WHERE se.STUDENT_ID=s.STUDENT_ID AND se.SYEAR='" . UserSyear() . "' AND se.SCHOOL_ID='" . UserSchool() . "'
			ORDER BY se.START_DATE DESC LIMIT 1) AS GRADE
		FROM students s
		WHERE s.STUDENT_ID='" . (int) $iv['STUDENT_ID'] . "'" );

	$student = $student[1];

	$notes = DBGet( "SELECT ID,STAFF_ID,BODY,CREATED_AT
		FROM next_intervention_notes
		WHERE INTERVENTION_ID='" . (int) $iv['ID'] . "'
		ORDER BY CREATED_AT DESC,ID DESC" );

	$accommodations = DBGet( "SELECT ID,STAFF_ID,BODY,CREATED_AT
		FROM next_intervention_accommodations
		WHERE INTERVENTION_ID='" . (int) $iv['ID'] . "'
		ORDER BY CREATED_AT,ID" );

	$staff = _nextIvStaff( array_merge(
		array_keys( $team ),
		array_column( (array) $notes, 'STAFF_ID' ),
		array_column( (array) $accommodations, 'STAFF_ID' ),
		array_filter( array_column( $team, 'addedBy' ) ),
		[ $iv['CLOSED_BY'] ]
	) );

	$name = function( $staff_id ) use ( $staff )
	{
		return isset( $staff[ (int) $staff_id ] ) ? $staff[ (int) $staff_id ]['name'] : 'Staff #' . (int) $staff_id;
	};

	$adv = _nextIvPeriodClass( $classes, 'adv' );

	$ohana = _nextIvPeriodClass( $classes, 'ohana' );

	$me = (int) User( 'STAFF_ID' );

	$mine = isset( $team[ $me ] ) ? $team[ $me ] : null;

	$open = $iv['STATUS'] === 'open';

	$members = [];

	foreach ( $team as $staff_id => $member )
	{
		$members[] = [
			'staffId' => $staff_id,
			'name' => $name( $staff_id ),
			'lastName' => isset( $staff[ $staff_id ] ) ? $staff[ $staff_id ]['lastName'] : '',
			'role' => _nextIvRole( $member ),
			'caseManager' => $member['caseManager'],
			'intervenist' => $member['intervenist'],
			'addedAt' => $member['addedAt'],
			'addedBy' => $member['addedBy'] ? $name( $member['addedBy'] ) : null,
			'classes' => array_map( function( $class )
			{
				return [ 'period' => $class['period'], 'courseTitle' => $class['courseTitle'] ];
			}, $member['classes'] ),
		];
	}

	// Case manager, intervenists, then teachers by period.
	$rank = function( $m )
	{
		return $m['caseManager'] ? 0 : ( $m['intervenist'] ? 1 : 2 );
	};

	usort( $members, function( $a, $b ) use ( $rank )
	{
		return ( $rank( $a ) <=> $rank( $b ) )
			?: strcmp( $a['classes'] ? $a['classes'][0]['period'] : '', $b['classes'] ? $b['classes'][0]['period'] : '' )
			?: strcasecmp( $a['lastName'], $b['lastName'] );
	} );

	return [
		'id' => (int) $iv['ID'],
		'status' => $iv['STATUS'],
		'startDate' => $iv['START_DATE'],
		'createdAt' => $iv['CREATED_AT'],
		'closedAt' => $iv['CLOSED_AT'],
		'closedBy' => $iv['CLOSED_BY'] ? $name( $iv['CLOSED_BY'] ) : null,
		'student' => [
			'studentId' => (int) $student['STUDENT_ID'],
			'name' => $student['LAST_NAME'] . ', ' . $student['FIRST_NAME'] . ( $student['MIDDLE_NAME'] ? ' ' . $student['MIDDLE_NAME'] : '' ),
			'firstName' => $student['FIRST_NAME'],
			'lastName' => $student['LAST_NAME'],
			'grade' => (string) $student['GRADE'],
			'photo' => _nextStudentPhoto( $student['STUDENT_ID'] ),
			'program' => _nextIvField( $student, 'Program' ),
			'position' => _nextIvField( $student, 'Position' ),
		],
		'caseManager' => [ 'staffId' => (int) $iv['CASE_MANAGER_ID'], 'name' => $name( $iv['CASE_MANAGER_ID'] ) ],
		'dorm' => $adv ? $adv['courseTitle'] : null,
		'da' => $adv && $adv['teacherId'] ? $name( $adv['teacherId'] ) : null,
		'ohana' => $ohana && $ohana['teacherId'] ? $name( $ohana['teacherId'] ) : null,
		'team' => $members,
		'accommodations' => array_values( array_map( function( $row ) use ( $name )
		{
			return [
				'id' => (int) $row['ID'],
				'body' => $row['BODY'],
				'by' => $name( $row['STAFF_ID'] ),
				'createdAt' => $row['CREATED_AT'],
			];
		}, (array) $accommodations ) ),
		'notes' => array_values( array_map( function( $row ) use ( $name, $team )
		{
			$staff_id = (int) $row['STAFF_ID'];

			return [
				'id' => (int) $row['ID'],
				'body' => $row['BODY'],
				'staffId' => $staff_id,
				'by' => $name( $staff_id ),
				'role' => _nextIvRole( isset( $team[ $staff_id ] ) ? $team[ $staff_id ] : null ),
				'createdAt' => $row['CREATED_AT'],
			];
		}, (array) $notes ) ),
		'can' => [
			'note' => $open,
			'accommodations' => $open && ( $admin || ( $mine && ( $mine['caseManager'] || $mine['intervenist'] ) ) ),
			'manage' => $admin,
		],
		'staff' => $admin ? _nextDeptStaff() : [],
	];
}

/**
 * Grades of the student's classes for a quarter, with their average
 *
 * @param int $id    Intervention ID.
 * @param int $mp_id Quarter ID, 0 for the current one.
 *
 * @return array NextStudentGradesData() + average { percent, courses }.
 */
function NextInterventionGrades( $id, $mp_id )
{
	list( $iv ) = _nextIvRequire( $id );

	$grades = NextStudentGradesData( $iv['STUDENT_ID'], $mp_id, false );

	$percents = array_filter( array_column( $grades['courses'], 'percent' ), function( $p )
	{
		return $p !== null;
	} );

	$grades['average'] = [
		'percent' => $percents ? round( array_sum( $percents ) / count( $percents ), 1 ) : null,
		'courses' => count( $percents ),
	];

	return $grades;
}

/**
 * One class's grade book for the student
 *
 * @param int $id               Intervention ID.
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Quarter ID.
 *
 * @return array
 */
function NextInterventionCourse( $id, $course_period_id, $mp_id )
{
	list( $iv ) = _nextIvRequire( $id );

	return NextStudentCourseData( $iv['STUDENT_ID'], $course_period_id, $mp_id );
}

/**
 * Text of a note or an accommodation, checked
 *
 * @param mixed $value Text.
 * @param int   $max   Maximum length.
 *
 * @return string Escaped text.
 */
function _nextIvText( $value, $max )
{
	$text = trim( is_scalar( $value ) ? (string) $value : '' );

	if ( $text === '' )
	{
		NextApiSend( 400, [ 'error' => 'body_required' ] );
	}

	if ( mb_strlen( $text ) > $max )
	{
		NextApiSend( 400, [ 'error' => 'body_too_long', 'max' => $max ] );
	}

	return NextApiText( $text, $max );
}

/**
 * Add a note to the log (team members, open interventions). Notes are never edited.
 *
 * @param array $body { id, body }
 *
 * @return array NextIntervention().
 */
function NextInterventionNote( $body )
{
	list( $iv ) = _nextIvRequire( (int) issetVal( $body['id'], 0 ), 'note' );

	DBInsert( 'next_intervention_notes', [
		'INTERVENTION_ID' => (int) $iv['ID'],
		'STAFF_ID' => (int) User( 'STAFF_ID' ),
		'BODY' => _nextIvText( issetVal( $body['body'], '' ), 10000 ),
	] );

	return NextIntervention( $iv['ID'], true );
}

/**
 * Add or remove an accommodation (case manager, intervenists, admins; open interventions)
 *
 * @param array $body { id, body } to add, { id, accommodationId, remove: true } to remove.
 *
 * @return array NextIntervention().
 */
function NextInterventionAccommodation( $body )
{
	list( $iv ) = _nextIvRequire( (int) issetVal( $body['id'], 0 ), 'accommodations' );

	if ( ! empty( $body['remove'] ) )
	{
		$accommodation_id = (int) issetVal( $body['accommodationId'], 0 );

		if ( ! DBGetOne( "SELECT 1 FROM next_intervention_accommodations
			WHERE ID='" . $accommodation_id . "'
			AND INTERVENTION_ID='" . (int) $iv['ID'] . "'" ) )
		{
			NextApiSend( 404, [ 'error' => 'accommodation_not_found' ] );
		}

		DBQuery( "DELETE FROM next_intervention_accommodations
			WHERE ID='" . $accommodation_id . "'
			AND INTERVENTION_ID='" . (int) $iv['ID'] . "'" );
	}
	else
	{
		DBInsert( 'next_intervention_accommodations', [
			'INTERVENTION_ID' => (int) $iv['ID'],
			'STAFF_ID' => (int) User( 'STAFF_ID' ),
			'BODY' => _nextIvText( issetVal( $body['body'], '' ), 500 ),
		] );
	}

	return NextIntervention( $iv['ID'] );
}

/**
 * Change an intervention (admins): add or remove an intervenist, change the case
 * manager or the start date, close or reopen it
 *
 * @param array $body { id, addStaffId?, removeStaffId?, caseManagerId?, startDate?, status? }
 *
 * @return array NextIntervention().
 */
function NextInterventionUpdate( $body )
{
	list( $iv ) = _nextIvRequire( (int) issetVal( $body['id'], 0 ), 'manage' );

	$id = (int) $iv['ID'];

	$me = (int) User( 'STAFF_ID' );

	if ( ! empty( $body['addStaffId'] ) )
	{
		$staff_id = _nextIvStaffMember( (int) $body['addStaffId'] );

		DBQuery( "INSERT INTO next_intervention_staff (INTERVENTION_ID,STAFF_ID,ADDED_BY)
			VALUES ('" . $id . "','" . $staff_id . "','" . $me . "')
			ON CONFLICT DO NOTHING" );
	}

	if ( ! empty( $body['removeStaffId'] ) )
	{
		DBQuery( "DELETE FROM next_intervention_staff
			WHERE INTERVENTION_ID='" . $id . "'
			AND STAFF_ID='" . (int) $body['removeStaffId'] . "'" );
	}

	$set = [];

	if ( ! empty( $body['caseManagerId'] ) )
	{
		$set['CASE_MANAGER_ID'] = _nextIvStaffMember( (int) $body['caseManagerId'] );
	}

	if ( isset( $body['startDate'] ) )
	{
		if ( ! NextApiIsDate( (string) $body['startDate'] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_date' ] );
		}

		$set['START_DATE'] = (string) $body['startDate'];
	}

	if ( isset( $body['status'] ) && $body['status'] !== $iv['STATUS'] )
	{
		if ( $body['status'] === 'closed' )
		{
			$set['STATUS'] = 'closed';
			$set['CLOSED_BY'] = $me;
			$set['CLOSED_AT'] = DBEscapeString( date( 'Y-m-d H:i:s' ) );
		}
		elseif ( $body['status'] === 'open' )
		{
			$open = _nextIvOpenFor( $iv['STUDENT_ID'], $id );

			if ( $open )
			{
				NextApiSend( 409, [ 'error' => 'already_open', 'id' => $open ] );
			}

			$set['STATUS'] = 'open';
			$set['CLOSED_BY'] = '';
			$set['CLOSED_AT'] = '';
		}
		else
		{
			NextApiSend( 400, [ 'error' => 'bad_status' ] );
		}
	}

	if ( $set )
	{
		DBUpdate( 'next_interventions', $set, [ 'ID' => $id ] );
	}

	return NextIntervention( $id );
}
