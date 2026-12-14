<?php
/**
 * Section planning (admin): load plans and one-off sections
 *
 * A load plan drafts the sections of a school year (course, term, period,
 * teacher) away from the live schedule. Loading it makes it the live schedule:
 * matched sections are updated in place (their students stay), the others are
 * created or deleted, and the plan is archived. Every other section setting
 * (seats, days, attendance, calendar, grading) comes from Course Express:
 * its defaults plus the override sets, resolved at load time.
 *
 * Plans never create courses. Sections with grades, attendance or grade book
 * assignments are never deleted: they are kept and listed.
 *
 * One editor at a time: the editing lock is released after 15 minutes without
 * activity, and another administrator can take it over.
 *
 * @package Next plugin
 */

/**
 * Minutes without activity after which an editing lock is released
 */
define( 'NEXT_PLAN_LOCK_MINUTES', 15 );

/**
 * Create the planning tables when missing
 */
function NextPlanInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( DBGetOne( "SELECT 1 WHERE to_regclass('next_teacher_rules') IS NOT NULL" ) )
	{
		return;
	}

	DBQuery( file_get_contents( __DIR__ . '/../planning.sql' ) );
}

/**
 * Admins with access to Scheduling > Courses; writes need edit rights
 *
 * @param bool $edit Check edit rights.
 */
function NextPlanAllowed( $edit = false )
{
	if ( ! AllowUse( 'Scheduling/Courses.php' )
		|| ( $edit && ! AllowEdit( 'Scheduling/Courses.php' ) ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	NextPlanInstall();
}

/**
 * Course Express status: active, defaults saved, problems with the defaults
 * Loads the Course Express functions when the module is active.
 *
 * @return array
 */
function NextPlanCourseExpress()
{
	global $RosarioModules;

	static $status = null;

	if ( $status !== null )
	{
		return $status;
	}

	$active = ! empty( $RosarioModules['Course_Express'] )
		&& file_exists( 'modules/Course_Express/includes/Sections.fnc.php' );

	$status = [ 'active' => $active, 'defaultsSet' => false, 'problems' => [] ];

	if ( ! $active )
	{
		$status['problems'][] = 'Course Express is not active. Activate it in School > Configuration > Modules.';

		return $status;
	}

	require_once 'modules/Course_Express/includes/Sections.fnc.php';
	require_once 'modules/Scheduling/includes/Courses.fnc.php';

	$status['defaultsSet'] = CourseExpressDefaultsAreSet();

	if ( ! $status['defaultsSet'] )
	{
		$status['problems'][] = 'Course Express section defaults are not set for this school year. Save them in Course Express > Section Defaults.';
	}

	return $status;
}

/**
 * Settings a new section of each course gets, from Course Express
 *
 * @param array $course_ids Course IDs.
 *
 * @return array [ course ID => [ raw => [...], seats, days, ..., sets, problems ] ]
 */
function _nextPlanCourseSettings( $course_ids )
{
	$ce = NextPlanCourseExpress();

	$out = [];

	if ( ! $ce['active'] )
	{
		foreach ( $course_ids as $course_id )
		{
			$out[ $course_id ] = [
				'raw' => null,
				'seats' => null,
				'days' => '',
				'attendance' => false,
				'gradeScale' => null,
				'calendar' => null,
				'classRank' => false,
				'honorRoll' => false,
				'sets' => [],
				'problems' => $ce['problems'],
			];
		}

		return $out;
	}

	$definitions = CourseExpressSettings();

	$sets = CourseExpressOverrideSetsGet();

	foreach ( $course_ids as $course_id )
	{
		$resolved = CourseExpressCourseSettings( $course_id, $sets );

		$values = $resolved['SETTINGS'];

		$problems = $ce['defaultsSet'] ? CourseExpressSettingsProblems( $values ) : $ce['problems'];

		$scale = (string) $values['GRADE_SCALE_ID'];

		$calendar = (string) $values['CALENDAR_ID'];

		$out[ $course_id ] = [
			'raw' => $values,
			'seats' => $values['TOTAL_SEATS'] !== '' ? (int) $values['TOTAL_SEATS'] : null,
			'days' => (string) $values['DAYS'],
			'attendance' => trim( (string) $values['DOES_ATTENDANCE'], ',' ) !== '',
			'gradeScale' => $scale !== '' ? issetVal( $definitions['GRADE_SCALE_ID']['OPTIONS'][ $scale ], null ) : null,
			'calendar' => $calendar !== '' ? issetVal( $definitions['CALENDAR_ID']['OPTIONS'][ $calendar ], null ) : null,
			'classRank' => $values['DOES_CLASS_RANK'] === 'Y',
			'honorRoll' => $values['DOES_HONOR_ROLL'] === 'Y',
			'sets' => array_values( $resolved['SETS'] ),
			'problems' => array_values( $problems ),
		];
	}

	return $out;
}

/**
 * Teachers of the school year and school
 *
 * Course Express only takes users with the teacher profile.
 *
 * @return array
 */
function _nextPlanTeachers()
{
	$staff = DBGet( "SELECT STAFF_ID,TITLE,FIRST_NAME,LAST_NAME
		FROM staff
		WHERE SYEAR='" . UserSyear() . "'
		AND PROFILE='teacher'
		AND (SCHOOLS IS NULL OR SCHOOLS='' OR position('," . UserSchool() . ",' IN SCHOOLS)>0)
		ORDER BY LAST_NAME,FIRST_NAME" );

	return NextAddDepartments( array_map( function( $teacher )
	{
		return [
			'staffId' => (int) $teacher['STAFF_ID'],
			'title' => $teacher['TITLE'],
			'firstName' => $teacher['FIRST_NAME'],
			'lastName' => $teacher['LAST_NAME'],
		];
	}, array_values( (array) $staff ) ) );
}

/**
 * Courses of the school year and school, with their requests and live sections
 *
 * @return array
 */
function _nextPlanCourses()
{
	$courses_RET = DBGet( "SELECT c.COURSE_ID,c.TITLE,c.SHORT_NAME,c.SUBJECT_ID,c.CREDIT_HOURS,
		(SELECT COUNT(*) FROM schedule_requests r
			WHERE r.COURSE_ID=c.COURSE_ID
			AND r.SYEAR=c.SYEAR
			AND r.SCHOOL_ID=c.SCHOOL_ID) AS REQUESTS,
		(SELECT COUNT(*) FROM course_periods cp
			WHERE cp.COURSE_ID=c.COURSE_ID
			AND cp.SYEAR=c.SYEAR
			AND cp.SCHOOL_ID=c.SCHOOL_ID) AS LIVE
		FROM courses c
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		WHERE c.SYEAR='" . UserSyear() . "'
		AND c.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY cs.SORT_ORDER IS NULL,cs.SORT_ORDER,cs.TITLE,c.TITLE" );

	$courses_RET = array_values( (array) $courses_RET );

	$settings = _nextPlanCourseSettings( array_map( function( $c )
	{
		return $c['COURSE_ID'];
	}, $courses_RET ) );

	return array_map( function( $course ) use ( $settings )
	{
		$s = $settings[ $course['COURSE_ID'] ];

		unset( $s['raw'] );

		return [
			'courseId' => (int) $course['COURSE_ID'],
			'title' => ParseMLField( $course['TITLE'] ),
			'shortName' => (string) $course['SHORT_NAME'],
			'subjectId' => (int) $course['SUBJECT_ID'],
			'credits' => $course['CREDIT_HOURS'] !== null && $course['CREDIT_HOURS'] !== '' ? (float) $course['CREDIT_HOURS'] : null,
			'requests' => (int) $course['REQUESTS'],
			'liveSections' => (int) $course['LIVE'],
			'settings' => $s,
		];
	}, $courses_RET );
}

/**
 * Course requests (Scheduling > Requests, Request Express), by student
 *
 * @return array
 */
function _nextPlanRequests()
{
	$rows = DBGet( "SELECT r.STUDENT_ID,r.COURSE_ID,s.FIRST_NAME,s.LAST_NAME,
		(SELECT sg.SHORT_NAME FROM student_enrollment se,school_gradelevels sg
			WHERE se.STUDENT_ID=r.STUDENT_ID
			AND se.SYEAR=r.SYEAR
			AND sg.ID=se.GRADE_ID
			ORDER BY se.START_DATE DESC
			LIMIT 1) AS GRADE
		FROM schedule_requests r
		JOIN students s ON s.STUDENT_ID=r.STUDENT_ID
		WHERE r.SYEAR='" . UserSyear() . "'
		AND r.SCHOOL_ID='" . UserSchool() . "'
		AND r.COURSE_ID IS NOT NULL
		ORDER BY s.LAST_NAME,s.FIRST_NAME" );

	$students = [];

	foreach ( (array) $rows as $row )
	{
		$id = (int) $row['STUDENT_ID'];

		if ( ! isset( $students[ $id ] ) )
		{
			$students[ $id ] = [
				'studentId' => $id,
				'name' => $row['LAST_NAME'] . ', ' . $row['FIRST_NAME'],
				'grade' => (string) $row['GRADE'],
				'courses' => [],
			];
		}

		if ( ! in_array( (int) $row['COURSE_ID'], $students[ $id ]['courses'], true ) )
		{
			$students[ $id ]['courses'][] = (int) $row['COURSE_ID'];
		}
	}

	return array_values( $students );
}

/**
 * Teacher requirements of the school year: defaults (staff 0) and per teacher
 *
 * @return array [ 'defaults' => rule, 'teachers' => [ staff ID => rule ] ]
 */
function NextTeacherRules()
{
	$rows = DBGet( "SELECT STAFF_ID,MIN_SECTIONS,MAX_SECTIONS,MIN_FREE,MAX_CONSECUTIVE,
		UNAVAILABLE_PERIODS,SUBJECTS,EXCLUSIVE_COURSES
		FROM next_teacher_rules
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" );

	$out = [
		'defaults' => _nextPlanRule( [] ),
		'teachers' => (object) [],
	];

	$teachers = [];

	foreach ( (array) $rows as $row )
	{
		if ( (int) $row['STAFF_ID'] === 0 )
		{
			$out['defaults'] = _nextPlanRule( $row );
		}
		else
		{
			$teachers[ (string) (int) $row['STAFF_ID'] ] = _nextPlanRule( $row );
		}
	}

	if ( $teachers )
	{
		$out['teachers'] = $teachers;
	}

	return $out;
}

/**
 * One rule row as JSON: null means not set (a teacher then follows the default)
 *
 * @param array $row DB row.
 *
 * @return array
 */
function _nextPlanRule( $row )
{
	$int = function( $value )
	{
		return isset( $value ) && $value !== '' ? (int) $value : null;
	};

	$list = function( $value )
	{
		if ( ! isset( $value ) )
		{
			return null;
		}

		return array_values( array_map( 'intval', array_filter( explode( ',', (string) $value ), 'strlen' ) ) );
	};

	return [
		'minSections' => $int( issetVal( $row['MIN_SECTIONS'] ) ),
		'maxSections' => $int( issetVal( $row['MAX_SECTIONS'] ) ),
		'minFree' => $int( issetVal( $row['MIN_FREE'] ) ),
		'maxConsecutive' => $int( issetVal( $row['MAX_CONSECUTIVE'] ) ),
		'unavailablePeriods' => $list( issetVal( $row['UNAVAILABLE_PERIODS'] ) ),
		'subjects' => $list( issetVal( $row['SUBJECTS'] ) ),
		'exclusiveCourses' => $list( issetVal( $row['EXCLUSIVE_COURSES'] ) ),
	];
}

/**
 * Teacher requirements page: rules, teachers, periods, subjects, courses
 *
 * @return array
 */
function NextTeacherRulesPage()
{
	NextPlanAllowed();

	return [
		'rules' => NextTeacherRules(),
		'teachers' => _nextPlanTeachers(),
		'periods' => _nextMasterPeriods(),
		'subjects' => _nextMasterSubjects(),
		'courses' => array_map( function( $c )
		{
			return [ 'courseId' => $c['courseId'], 'title' => $c['title'], 'subjectId' => $c['subjectId'] ];
		}, _nextPlanCoursesLite() ),
		'canEdit' => AllowEdit( 'Scheduling/Courses.php' ),
	];
}

/**
 * Courses: ID, title, subject only
 *
 * @return array
 */
function _nextPlanCoursesLite()
{
	$rows = DBGet( "SELECT c.COURSE_ID,c.TITLE,c.SUBJECT_ID
		FROM courses c
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		WHERE c.SYEAR='" . UserSyear() . "'
		AND c.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY cs.SORT_ORDER IS NULL,cs.SORT_ORDER,cs.TITLE,c.TITLE" );

	return array_map( function( $c )
	{
		return [
			'courseId' => (int) $c['COURSE_ID'],
			'title' => ParseMLField( $c['TITLE'] ),
			'subjectId' => (int) $c['SUBJECT_ID'],
		];
	}, array_values( (array) $rows ) );
}

/**
 * Save the requirements of one teacher, or the defaults (staffId 0)
 *
 * @param array $body { staffId, minSections, maxSections, minFree, maxConsecutive,
 *                      unavailablePeriods, subjects, exclusiveCourses, remove }
 *
 * @return array Rules.
 */
function NextTeacherRulesSave( $body )
{
	NextPlanAllowed( true );

	$staff_id = (int) issetVal( $body['staffId'], 0 );

	if ( $staff_id
		&& ! in_array( $staff_id, array_column( _nextPlanTeachers(), 'staffId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_teacher' ] );
	}

	$where = [ 'SYEAR' => UserSyear(), 'SCHOOL_ID' => UserSchool(), 'STAFF_ID' => $staff_id ];

	DBQuery( "DELETE FROM next_teacher_rules
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STAFF_ID='" . $staff_id . "'" );

	if ( ! empty( $body['remove'] ) )
	{
		return [ 'rules' => NextTeacherRules() ];
	}

	$int = function( $key ) use ( $body )
	{
		if ( ! isset( $body[ $key ] ) || $body[ $key ] === '' || $body[ $key ] === null )
		{
			return null;
		}

		$value = (int) $body[ $key ];

		if ( $value < 0 || $value > 99 )
		{
			NextApiSend( 400, [ 'error' => 'bad_value', 'field' => $key ] );
		}

		return $value;
	};

	$list = function( $key ) use ( $body )
	{
		if ( ! isset( $body[ $key ] ) || ! is_array( $body[ $key ] ) )
		{
			return null;
		}

		return ',' . implode( ',', array_unique( array_map( 'intval', $body[ $key ] ) ) ) . ',';
	};

	$columns = [
		'MIN_SECTIONS' => $int( 'minSections' ),
		'MAX_SECTIONS' => $int( 'maxSections' ),
		'MIN_FREE' => $int( 'minFree' ),
		'MAX_CONSECUTIVE' => $int( 'maxConsecutive' ),
		'UNAVAILABLE_PERIODS' => $list( 'unavailablePeriods' ),
		'SUBJECTS' => $staff_id ? $list( 'subjects' ) : null,
		'EXCLUSIVE_COURSES' => $staff_id ? $list( 'exclusiveCourses' ) : null,
	];

	$values = [];

	foreach ( $columns as $column => $value )
	{
		if ( $value === ',,' )
		{
			$value = ',';
		}

		$values[] = $value === null ? 'NULL' : "'" . DBEscapeString( (string) $value ) . "'";
	}

	DBQuery( "INSERT INTO next_teacher_rules (SYEAR,SCHOOL_ID,STAFF_ID," . implode( ',', array_keys( $columns ) ) . ",UPDATED_AT)
		VALUES ('" . UserSyear() . "','" . UserSchool() . "','" . $staff_id . "'," . implode( ',', $values ) . ",CURRENT_TIMESTAMP)" );

	return [ 'rules' => NextTeacherRules() ];
}

// Plans ------------------------------------------------------------------------

/**
 * Plan row of the current school year and school, with its lock state
 *
 * @param int $plan_id Plan ID.
 *
 * @return array DB row.
 */
function _nextPlanGetRow( $plan_id )
{
	$rows = DBGet( "SELECT p.*,
		CASE WHEN p.LOCK_STAFF_ID IS NOT NULL
			AND p.LOCK_AT>CURRENT_TIMESTAMP - INTERVAL '" . NEXT_PLAN_LOCK_MINUTES . " minutes'
			THEN 'Y' ELSE NULL END AS LOCK_ACTIVE,
		(SELECT COUNT(*) FROM next_plan_sections ps WHERE ps.PLAN_ID=p.ID AND NOT ps.DELETED) AS SECTIONS
		FROM next_plans p
		WHERE p.ID='" . (int) $plan_id . "'
		AND p.SYEAR='" . UserSyear() . "'
		AND p.SCHOOL_ID='" . UserSchool() . "'" );

	if ( ! $rows )
	{
		NextApiSend( 404, [ 'error' => 'plan_not_found' ] );
	}

	return $rows[1];
}

/**
 * Plan summary for JSON
 *
 * @param array  $row   Plan row.
 * @param string $token Editing lock token of the caller (optional).
 *
 * @return array
 */
function _nextPlanPayload( $row, $token = '' )
{
	$names = _nextPlanStaffNames( [ $row['CREATED_BY'], $row['LOADED_BY'], $row['LOCK_STAFF_ID'] ] );

	$lock = null;

	if ( $row['LOCK_ACTIVE'] === 'Y' && $row['STATUS'] === 'draft' )
	{
		$lock = [
			'staffId' => (int) $row['LOCK_STAFF_ID'],
			'name' => issetVal( $names[ (int) $row['LOCK_STAFF_ID'] ], '' ),
			'at' => $row['LOCK_AT'],
			'mine' => $token !== '' && hash_equals( (string) $row['LOCK_TOKEN'], $token ),
		];
	}

	return [
		'id' => (int) $row['ID'],
		'title' => $row['TITLE'],
		'notes' => (string) $row['NOTES'],
		'status' => $row['STATUS'],
		'sections' => (int) $row['SECTIONS'],
		'createdBy' => issetVal( $names[ (int) $row['CREATED_BY'] ], null ),
		'createdAt' => $row['CREATED_AT'],
		'updatedAt' => $row['UPDATED_AT'] ? $row['UPDATED_AT'] : $row['CREATED_AT'],
		'loadedBy' => $row['LOADED_BY'] ? issetVal( $names[ (int) $row['LOADED_BY'] ], null ) : null,
		'loadedAt' => $row['LOADED_AT'],
		'loadSummary' => $row['LOAD_SUMMARY'] ? json_decode( $row['LOAD_SUMMARY'], true ) : null,
		'lock' => $lock,
	];
}

/**
 * Staff names by ID
 *
 * @param array $staff_ids Staff IDs (empty values skipped).
 *
 * @return array [ staff ID => "First Last" ]
 */
function _nextPlanStaffNames( $staff_ids )
{
	$staff_ids = array_filter( array_map( 'intval', $staff_ids ) );

	if ( ! $staff_ids )
	{
		return [];
	}

	$rows = DBGet( "SELECT STAFF_ID,FIRST_NAME,LAST_NAME
		FROM staff
		WHERE STAFF_ID IN (" . implode( ',', $staff_ids ) . ")" );

	$names = [];

	foreach ( (array) $rows as $row )
	{
		$names[ (int) $row['STAFF_ID'] ] = $row['FIRST_NAME'] . ' ' . $row['LAST_NAME'];
	}

	return $names;
}

/**
 * Plans of the school year
 *
 * @return array
 */
function NextPlans()
{
	NextPlanAllowed();

	$ids = DBGet( "SELECT ID
		FROM next_plans
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY STATUS='loaded',COALESCE(UPDATED_AT,CREATED_AT) DESC" );

	$plans = [];

	foreach ( (array) $ids as $id )
	{
		$plans[] = _nextPlanPayload( _nextPlanGetRow( $id['ID'] ) );
	}

	return [
		'plans' => $plans,
		'syear' => (int) UserSyear(),
		'canEdit' => AllowEdit( 'Scheduling/Courses.php' ),
		'courseExpress' => NextPlanCourseExpress(),
		'liveSections' => (int) DBGetOne( "SELECT COUNT(*) FROM course_periods
			WHERE SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'" ),
	];
}

/**
 * Create a plan (always blank)
 *
 * @param array $body { title, notes }
 *
 * @return array { id }
 */
function NextPlanCreate( $body )
{
	NextPlanAllowed( true );

	$title = trim( (string) issetVal( $body['title'], '' ) );

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'title_required' ] );
	}

	$id = DBInsert( 'next_plans', [
		'SYEAR' => UserSyear(),
		'SCHOOL_ID' => UserSchool(),
		'TITLE' => NextApiText( $title, 100 ),
		'NOTES' => NextApiText( (string) issetVal( $body['notes'], '' ), 2000 ),
		'STATUS' => 'draft',
		'CREATED_BY' => User( 'STAFF_ID' ),
	], 'id' );

	return [ 'id' => (int) $id ];
}

/**
 * Rename a plan or change its notes
 *
 * @param array $body { id, title, notes }
 *
 * @return array Plan.
 */
function NextPlanRename( $body )
{
	NextPlanAllowed( true );

	$plan = _nextPlanGetRow( (int) issetVal( $body['id'], 0 ) );

	$title = trim( (string) issetVal( $body['title'], '' ) );

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'title_required' ] );
	}

	DBUpdate( 'next_plans', [
		'TITLE' => NextApiText( $title, 100 ),
		'NOTES' => NextApiText( (string) issetVal( $body['notes'], '' ), 2000 ),
	], [ 'ID' => (int) $plan['ID'] ] );

	return [ 'plan' => _nextPlanPayload( _nextPlanGetRow( $plan['ID'] ) ) ];
}

/**
 * Delete a plan; a draft open by someone else cannot be deleted
 *
 * @param array $body { id, token }
 *
 * @return array
 */
function NextPlanDelete( $body )
{
	NextPlanAllowed( true );

	$plan = _nextPlanGetRow( (int) issetVal( $body['id'], 0 ) );

	$token = (string) issetVal( $body['token'], '' );

	if ( $plan['STATUS'] === 'draft'
		&& $plan['LOCK_ACTIVE'] === 'Y'
		&& ! hash_equals( (string) $plan['LOCK_TOKEN'], $token ) )
	{
		NextApiSend( 409, [ 'error' => 'plan_locked', 'plan' => _nextPlanPayload( $plan ) ] );
	}

	DBQuery( "DELETE FROM next_plans WHERE ID='" . (int) $plan['ID'] . "'" );

	return [ 'deleted' => true ];
}

/**
 * Check the lock token format
 *
 * @param mixed $token Token.
 *
 * @return string
 */
function _nextPlanToken( $token )
{
	$token = (string) $token;

	if ( ! preg_match( '/^[A-Za-z0-9-]{8,64}$/', $token ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_token' ] );
	}

	return $token;
}

/**
 * Take the editing lock of a draft (or refresh it)
 *
 * @param array $body { id, token, takeover }
 *
 * @return array Plan.
 */
function NextPlanLock( $body )
{
	NextPlanAllowed( true );

	$token = _nextPlanToken( issetVal( $body['token'], '' ) );

	$plan = _nextPlanGetRow( (int) issetVal( $body['id'], 0 ) );

	if ( $plan['STATUS'] !== 'draft' )
	{
		NextApiSend( 409, [ 'error' => 'plan_loaded' ] );
	}

	// The same tab after a reload: its old page still holds the lock (its unlock
	// may arrive later, with the old token, and then changes nothing).
	$previous = is_string( issetVal( $body['previous'] ) ) ? $body['previous'] : '';

	$reload = $previous !== ''
		&& (int) $plan['LOCK_STAFF_ID'] === (int) User( 'STAFF_ID' )
		&& hash_equals( (string) $plan['LOCK_TOKEN'], $previous );

	if ( $plan['LOCK_ACTIVE'] === 'Y'
		&& ! hash_equals( (string) $plan['LOCK_TOKEN'], $token )
		&& ! $reload
		&& empty( $body['takeover'] ) )
	{
		NextApiSend( 409, [ 'error' => 'plan_locked', 'plan' => _nextPlanPayload( $plan, $token ) ] );
	}

	DBQuery( "UPDATE next_plans
		SET LOCK_STAFF_ID='" . (int) User( 'STAFF_ID' ) . "',
		LOCK_TOKEN='" . DBEscapeString( $token ) . "',
		LOCK_AT=CURRENT_TIMESTAMP
		WHERE ID='" . (int) $plan['ID'] . "'" );

	return [ 'plan' => _nextPlanPayload( _nextPlanGetRow( $plan['ID'] ), $token ) ];
}

/**
 * Keep the lock while the editor is in use
 *
 * @param array $body { id, token }
 *
 * @return array Plan.
 */
function NextPlanHeartbeat( $body )
{
	NextPlanAllowed( true );

	$token = _nextPlanToken( issetVal( $body['token'], '' ) );

	$plan = _nextPlanRequireLock( (int) issetVal( $body['id'], 0 ), $token );

	return [ 'plan' => _nextPlanPayload( $plan, $token ) ];
}

/**
 * Release the lock (leaving the editor)
 *
 * @param array $body { id, token }
 *
 * @return array
 */
function NextPlanUnlock( $body )
{
	NextPlanAllowed( true );

	$token = _nextPlanToken( issetVal( $body['token'], '' ) );

	DBQuery( "UPDATE next_plans
		SET LOCK_STAFF_ID=NULL,LOCK_TOKEN=NULL,LOCK_AT=NULL
		WHERE ID='" . (int) issetVal( $body['id'], 0 ) . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND LOCK_TOKEN='" . DBEscapeString( $token ) . "'" );

	return [ 'released' => true ];
}

/**
 * The caller must hold the lock of a draft; refreshes it
 *
 * @param int    $plan_id Plan ID.
 * @param string $token   Lock token.
 *
 * @return array Plan row.
 */
function _nextPlanRequireLock( $plan_id, $token )
{
	$plan = _nextPlanGetRow( $plan_id );

	if ( $plan['STATUS'] !== 'draft' )
	{
		NextApiSend( 409, [ 'error' => 'plan_loaded' ] );
	}

	if ( $plan['LOCK_ACTIVE'] !== 'Y'
		|| ! hash_equals( (string) $plan['LOCK_TOKEN'], $token ) )
	{
		NextApiSend( 409, [ 'error' => 'lock_lost', 'plan' => _nextPlanPayload( $plan, $token ) ] );
	}

	DBQuery( "UPDATE next_plans SET LOCK_AT=CURRENT_TIMESTAMP WHERE ID='" . (int) $plan['ID'] . "'" );

	return $plan;
}

/**
 * Sections of a plan
 *
 * @param int  $plan_id     Plan ID.
 * @param bool $with_deleted Include deleted ones.
 *
 * @return array
 */
function _nextPlanSections( $plan_id, $with_deleted = false )
{
	$rows = DBGet( "SELECT ID,COURSE_ID,MARKING_PERIOD_ID,PERIOD_ID,TEACHER_ID,DELETED
		FROM next_plan_sections
		WHERE PLAN_ID='" . (int) $plan_id . "'" .
		( $with_deleted ? '' : ' AND NOT DELETED' ) . "
		ORDER BY ID" );

	return array_map( '_nextPlanSectionPayload', array_values( (array) $rows ) );
}

/**
 * Plan section for JSON
 *
 * @param array $row DB row.
 *
 * @return array
 */
function _nextPlanSectionPayload( $row )
{
	return [
		'id' => (int) $row['ID'],
		'courseId' => (int) $row['COURSE_ID'],
		'termId' => (int) $row['MARKING_PERIOD_ID'],
		'periodId' => $row['PERIOD_ID'] ? (int) $row['PERIOD_ID'] : null,
		'teacherId' => $row['TEACHER_ID'] ? (int) $row['TEACHER_ID'] : null,
		'deleted' => $row['DELETED'] === 't' || $row['DELETED'] === true || $row['DELETED'] === '1',
	];
}

/**
 * One plan with everything the editor needs
 *
 * @param int    $plan_id Plan ID.
 * @param string $token   Lock token of the editor (optional).
 *
 * @return array
 */
function NextPlan( $plan_id, $token = '' )
{
	NextPlanAllowed();

	$plan = _nextPlanGetRow( $plan_id );

	return [
		'plan' => _nextPlanPayload( $plan, $token ),
		'canEdit' => AllowEdit( 'Scheduling/Courses.php' ),
		'courseExpress' => NextPlanCourseExpress(),
		'terms' => _nextMasterTerms(),
		'periods' => _nextMasterPeriods(),
		'subjects' => _nextMasterSubjects(),
		'teachers' => _nextPlanTeachers(),
		'courses' => _nextPlanCourses(),
		'sections' => _nextPlanSections( $plan['ID'] ),
		'requests' => _nextPlanRequests(),
		'rules' => NextTeacherRules(),
	];
}

/**
 * Change the sections of a plan: create, update, delete, restore
 *
 * Operations run in order, in one transaction. Created sections get a key
 * from the client, answered with their ID (undo deletes them by ID).
 *
 * @param array $body { id, token, ops: [ { op: create, key, courseId, termId, periodId, teacherId }
 *                    | { op: update, sectionId, courseId?, termId?, periodId?, teacherId? }
 *                    | { op: delete|restore, sectionId } ] }
 *
 * @return array { created: { key => id }, sections: [ changed sections ], plan }
 */
function NextPlanSectionsApply( $body )
{
	NextPlanAllowed( true );

	$token = _nextPlanToken( issetVal( $body['token'], '' ) );

	$plan = _nextPlanRequireLock( (int) issetVal( $body['id'], 0 ), $token );

	$ops = isset( $body['ops'] ) && is_array( $body['ops'] ) ? $body['ops'] : [];

	if ( ! $ops || count( $ops ) > 500 )
	{
		NextApiSend( 400, [ 'error' => 'bad_ops' ] );
	}

	$valid = [
		'courseId' => array_flip( array_column( _nextPlanCoursesLite(), 'courseId' ) ),
		'termId' => array_flip( array_column( _nextMasterTerms(), 'id' ) ),
		'periodId' => array_flip( array_column( _nextMasterPeriods(), 'periodId' ) ),
		'teacherId' => array_flip( array_column( _nextPlanTeachers(), 'staffId' ) ),
	];

	$columns = [
		'courseId' => 'COURSE_ID',
		'termId' => 'MARKING_PERIOD_ID',
		'periodId' => 'PERIOD_ID',
		'teacherId' => 'TEACHER_ID',
	];

	// Validate everything first: nothing is written when one operation is wrong.
	$own = array_flip( array_map( 'intval', array_column(
		(array) DBGet( "SELECT ID FROM next_plan_sections WHERE PLAN_ID='" . (int) $plan['ID'] . "'" ),
		'ID'
	) ) );

	$value = function( $op, $field ) use ( $valid )
	{
		$v = issetVal( $op[ $field ] );

		if ( $v === null || $v === '' || $v === 0 )
		{
			if ( $field === 'courseId' || $field === 'termId' )
			{
				NextApiSend( 400, [ 'error' => 'bad_ops', 'field' => $field ] );
			}

			return null;
		}

		if ( ! isset( $valid[ $field ][ (int) $v ] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_ops', 'field' => $field ] );
		}

		return (int) $v;
	};

	$sql = '';

	$creates = [];

	$touched = [];

	foreach ( $ops as $op )
	{
		$kind = (string) issetVal( $op['op'], '' );

		if ( $kind === 'create' )
		{
			$creates[] = [
				'key' => (string) issetVal( $op['key'], '' ),
				'values' => [
					'COURSE_ID' => $value( $op, 'courseId' ),
					'MARKING_PERIOD_ID' => $value( $op, 'termId' ),
					'PERIOD_ID' => $value( $op, 'periodId' ),
					'TEACHER_ID' => $value( $op, 'teacherId' ),
				],
			];

			continue;
		}

		$section_id = (int) issetVal( $op['sectionId'], 0 );

		if ( ! isset( $own[ $section_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_ops', 'field' => 'sectionId' ] );
		}

		$touched[ $section_id ] = true;

		if ( $kind === 'delete' || $kind === 'restore' )
		{
			$sql .= "UPDATE next_plan_sections SET DELETED=" . ( $kind === 'delete' ? 'TRUE' : 'FALSE' ) . ",UPDATED_AT=CURRENT_TIMESTAMP
				WHERE ID='" . $section_id . "';";

			continue;
		}

		if ( $kind !== 'update' )
		{
			NextApiSend( 400, [ 'error' => 'bad_ops', 'field' => 'op' ] );
		}

		$set = [];

		foreach ( $columns as $field => $column )
		{
			if ( array_key_exists( $field, $op ) )
			{
				$v = $value( $op, $field );

				$set[] = $column . '=' . ( $v === null ? 'NULL' : "'" . $v . "'" );
			}
		}

		if ( $set )
		{
			$sql .= "UPDATE next_plan_sections SET " . implode( ',', $set ) . ",UPDATED_AT=CURRENT_TIMESTAMP
				WHERE ID='" . $section_id . "';";
		}
	}

	db_trans_start();

	if ( $sql !== '' )
	{
		DBQuery( $sql );
	}

	$created = [];

	foreach ( $creates as $create )
	{
		$id = DBInsert( 'next_plan_sections', [ 'PLAN_ID' => (int) $plan['ID'] ] + $create['values'], 'id' );

		$touched[ (int) $id ] = true;

		if ( $create['key'] !== '' )
		{
			$created[ $create['key'] ] = (int) $id;
		}
	}

	DBQuery( "UPDATE next_plans SET UPDATED_AT=CURRENT_TIMESTAMP WHERE ID='" . (int) $plan['ID'] . "'" );

	db_trans_commit();

	$sections = DBGet( "SELECT ID,COURSE_ID,MARKING_PERIOD_ID,PERIOD_ID,TEACHER_ID,DELETED
		FROM next_plan_sections
		WHERE ID IN (" . implode( ',', array_map( 'intval', array_keys( $touched ) ) ) . ")
		ORDER BY ID" );

	return [
		'created' => $created ? $created : (object) [],
		'sections' => array_map( '_nextPlanSectionPayload', array_values( (array) $sections ) ),
		'plan' => _nextPlanPayload( _nextPlanGetRow( $plan['ID'] ), $token ),
	];
}

// Loading ----------------------------------------------------------------------

/**
 * Do two meetings clash? Same period, terms at the same time, a shared day
 * Empty days means every day.
 *
 * @param array $a     [ termStart, termEnd, periodId, days ].
 * @param array $b     Same.
 *
 * @return bool
 */
function _nextPlanClash( $a, $b )
{
	if ( ! $a['periodId'] || $a['periodId'] !== $b['periodId'] )
	{
		return false;
	}

	if ( $a['start'] > $b['end'] || $b['start'] > $a['end'] )
	{
		return false;
	}

	if ( $a['days'] === '' || $b['days'] === '' )
	{
		return true;
	}

	foreach ( str_split( $a['days'] ) as $day )
	{
		if ( strpos( $b['days'], $day ) !== false )
		{
			return true;
		}
	}

	return false;
}

/**
 * What loading the plan would do
 *
 * Plan and live sections are grouped by course and term. In each group, a plan
 * section matches a live one with the same teacher and period, then the same
 * teacher, then the same period, then any left. Live sections with grades or
 * attendance are matched first, as they can never be deleted.
 *
 * @param array $plan Plan row.
 *
 * @return array
 */
function _nextPlanLoadAnalyze( $plan )
{
	$ce = NextPlanCourseExpress();

	$terms = [];

	foreach ( _nextMasterTerms() as $term )
	{
		$terms[ $term['id'] ] = $term;
	}

	$periods = [];

	$order = 0;

	foreach ( _nextMasterPeriods() as $period )
	{
		$period['order'] = $order++;

		$periods[ $period['periodId'] ] = $period;
	}

	$teachers = [];

	foreach ( _nextPlanTeachers() as $teacher )
	{
		$teachers[ $teacher['staffId'] ] = $teacher;
	}

	$courses = [];

	foreach ( _nextPlanCoursesLite() as $course )
	{
		$courses[ $course['courseId'] ] = $course;
	}

	$sections = _nextPlanSections( $plan['ID'] );

	$settings = _nextPlanCourseSettings( array_unique( array_column( $sections, 'courseId' ) ) );

	$blockers = [];

	if ( ! $ce['active'] || ! $ce['defaultsSet'] )
	{
		foreach ( $ce['problems'] as $problem )
		{
			$blockers[] = [ 'text' => $problem, 'sectionIds' => [] ];
		}
	}

	if ( ! $sections )
	{
		$blockers[] = [ 'text' => 'The plan has no sections.', 'sectionIds' => [] ];
	}

	$no_teacher = $no_period = $bad = [];

	$course_problems = [];

	foreach ( $sections as $s )
	{
		if ( ! isset( $courses[ $s['courseId'] ] ) || ! isset( $terms[ $s['termId'] ] ) )
		{
			$bad[] = $s['id'];

			continue;
		}

		if ( ! $s['teacherId'] )
		{
			$no_teacher[] = $s['id'];
		}
		elseif ( ! isset( $teachers[ $s['teacherId'] ] ) )
		{
			$bad[] = $s['id'];
		}

		if ( ! $s['periodId'] )
		{
			$no_period[] = $s['id'];
		}
		elseif ( ! isset( $periods[ $s['periodId'] ] ) )
		{
			$bad[] = $s['id'];
		}

		if ( $ce['defaultsSet'] && $settings[ $s['courseId'] ]['problems'] )
		{
			$course_problems[ $s['courseId'] ][] = $s['id'];
		}
	}

	if ( $no_teacher )
	{
		$blockers[] = [ 'text' => count( $no_teacher ) . ' section(s) have no teacher.', 'sectionIds' => $no_teacher ];
	}

	if ( $no_period )
	{
		$blockers[] = [ 'text' => count( $no_period ) . ' section(s) have no period.', 'sectionIds' => $no_period ];
	}

	if ( $bad )
	{
		$blockers[] = [ 'text' => count( $bad ) . ' section(s) use a course, term, period or teacher that no longer exists.', 'sectionIds' => $bad ];
	}

	foreach ( $course_problems as $course_id => $ids )
	{
		$blockers[] = [
			'text' => $courses[ $course_id ]['title'] . ': ' . implode( ' ', $settings[ $course_id ]['problems'] ),
			'sectionIds' => $ids,
		];
	}

	// Live sections and what protects them.
	$live = _nextMasterSections( '' );

	$protected = [];

	if ( $live )
	{
		$protect_RET = DBGet( "SELECT cp.COURSE_PERIOD_ID,
			CASE WHEN EXISTS(SELECT 1 FROM student_report_card_grades g WHERE g.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID)
				OR EXISTS(SELECT 1 FROM gradebook_grades g WHERE g.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID) THEN 'Y' END AS GRADES,
			CASE WHEN EXISTS(SELECT 1 FROM attendance_period a WHERE a.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID) THEN 'Y' END AS ATTENDANCE,
			CASE WHEN EXISTS(SELECT 1 FROM gradebook_assignments a WHERE a.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID) THEN 'Y' END AS ASSIGNMENTS
			FROM course_periods cp
			WHERE cp.SYEAR='" . UserSyear() . "'
			AND cp.SCHOOL_ID='" . UserSchool() . "'" );

		foreach ( (array) $protect_RET as $row )
		{
			$why = array_keys( array_filter( [
				'grades' => $row['GRADES'] === 'Y',
				'attendance' => $row['ATTENDANCE'] === 'Y',
				'assignments' => $row['ASSIGNMENTS'] === 'Y',
			] ) );

			if ( $why )
			{
				$protected[ (int) $row['COURSE_PERIOD_ID'] ] = $why;
			}
		}
	}

	// Students in live sections now (or later).
	$roster = [];

	$student_names = [];

	if ( $live )
	{
		$roster_RET = DBGet( "SELECT ss.COURSE_PERIOD_ID,ss.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,
			(SELECT sg.SHORT_NAME FROM student_enrollment se,school_gradelevels sg
				WHERE se.STUDENT_ID=ss.STUDENT_ID
				AND se.SYEAR=ss.SYEAR
				AND sg.ID=se.GRADE_ID
				ORDER BY se.START_DATE DESC
				LIMIT 1) AS GRADE
			FROM schedule ss
			JOIN students s ON s.STUDENT_ID=ss.STUDENT_ID
			WHERE ss.SYEAR='" . UserSyear() . "'
			AND ss.SCHOOL_ID='" . UserSchool() . "'
			AND (ss.END_DATE IS NULL OR ss.END_DATE>='" . DBDate() . "')" );

		foreach ( (array) $roster_RET as $row )
		{
			$roster[ (int) $row['COURSE_PERIOD_ID'] ][ (int) $row['STUDENT_ID'] ] = true;

			$student_names[ (int) $row['STUDENT_ID'] ] = [
				'studentId' => (int) $row['STUDENT_ID'],
				'name' => $row['LAST_NAME'] . ', ' . $row['FIRST_NAME'],
				'grade' => (string) $row['GRADE'],
			];
		}
	}

	// Group and match.
	$groups = [];

	foreach ( $sections as $s )
	{
		$groups[ $s['courseId'] . ':' . $s['termId'] ]['plan'][] = $s;
	}

	foreach ( $live as $cp )
	{
		$cp['protected'] = isset( $protected[ $cp['coursePeriodId'] ] );

		$cp['periodId'] = $cp['meetings'] ? $cp['meetings'][0]['periodId'] : null;

		$groups[ $cp['courseId'] . ':' . $cp['term']['id'] ]['live'][] = $cp;
	}

	$matches = $creates = $deletes = $kept = [];

	$passes = [
		function( $p, $l ) { return $p['teacherId'] === $l['teacherId'] && $p['periodId'] === $l['periodId']; },
		function( $p, $l ) { return $p['teacherId'] === $l['teacherId']; },
		function( $p, $l ) { return $p['periodId'] === $l['periodId']; },
		function( $p, $l ) { return true; },
	];

	foreach ( $groups as $group )
	{
		$plan_left = issetVal( $group['plan'], [] );

		$live_left = issetVal( $group['live'], [] );

		// Protected first, then by ID: deterministic.
		usort( $live_left, function( $a, $b )
		{
			return ( $b['protected'] <=> $a['protected'] ) ?: $a['coursePeriodId'] <=> $b['coursePeriodId'];
		} );

		foreach ( $passes as $pass )
		{
			foreach ( $plan_left as $pi => $p )
			{
				foreach ( $live_left as $li => $l )
				{
					if ( $pass( $p, $l ) )
					{
						$matches[] = [ 'plan' => $p, 'live' => $l ];

						unset( $plan_left[ $pi ], $live_left[ $li ] );

						break;
					}
				}
			}
		}

		foreach ( $plan_left as $p )
		{
			$creates[] = $p;
		}

		foreach ( $live_left as $l )
		{
			if ( $l['protected'] )
			{
				$kept[] = $l;
			}
			else
			{
				$deletes[] = $l;
			}
		}
	}

	$teacher_name = function( $id ) use ( $teachers )
	{
		if ( ! $id || ! isset( $teachers[ $id ] ) )
		{
			$names = _nextPlanStaffNames( [ $id ] );

			return issetVal( $names[ (int) $id ], 'No teacher' );
		}

		return $teachers[ $id ]['lastName'] . ', ' . $teachers[ $id ]['firstName'];
	};

	$period_name = function( $id ) use ( $periods )
	{
		return $id && isset( $periods[ $id ] ) ? $periods[ $id ]['title'] : 'No period';
	};

	$course_title = function( $id ) use ( $courses )
	{
		return isset( $courses[ $id ] ) ? $courses[ $id ]['title'] : '#' . $id;
	};

	$term_name = function( $id ) use ( $terms )
	{
		return isset( $terms[ $id ] ) ? $terms[ $id ]['title'] : '#' . $id;
	};

	// Live section meetings after the load, for the clash check.
	$after = [];

	$before = [];

	foreach ( $live as $cp )
	{
		$meetings = [];

		foreach ( $cp['meetings'] as $m )
		{
			$meetings[] = [
				'start' => $cp['term']['startDate'],
				'end' => $cp['term']['endDate'],
				'periodId' => $m['periodId'],
				'days' => $m['days'],
			];
		}

		$before[ $cp['coursePeriodId'] ] = $meetings;
	}

	$update_rows = [];

	foreach ( $matches as $match )
	{
		$p = $match['plan'];

		$l = $match['live'];

		$set = isset( $settings[ $p['courseId'] ] ) ? $settings[ $p['courseId'] ] : null;

		$days = $set ? $set['days'] : '';

		$after[ $l['coursePeriodId'] ] = [ [
			'start' => $l['term']['startDate'],
			'end' => $l['term']['endDate'],
			'periodId' => $p['periodId'],
			'days' => $days,
		] ];

		$changes = [];

		if ( $p['teacherId'] !== $l['teacherId'] )
		{
			$changes[] = 'Teacher: ' . $teacher_name( $l['teacherId'] ) . ' → ' . $teacher_name( $p['teacherId'] );
		}

		$old_meets = implode( ', ', array_map( function( $m ) use ( $period_name )
		{
			return $period_name( $m['periodId'] ) . ( $m['days'] !== '' ? ' ' . $m['days'] : '' );
		}, $l['meetings'] ) );

		$new_meets = $period_name( $p['periodId'] ) . ( $days !== '' ? ' ' . $days : '' );

		if ( $old_meets !== $new_meets )
		{
			$changes[] = 'Meets: ' . ( $old_meets !== '' ? $old_meets : 'nothing' ) . ' → ' . $new_meets;
		}

		if ( $set && $set['seats'] !== $l['totalSeats'] )
		{
			$changes[] = 'Seats: ' . ( $l['totalSeats'] === null ? 'none' : $l['totalSeats'] ) . ' → ' . ( $set['seats'] === null ? 'none' : $set['seats'] );
		}

		$update_rows[] = [
			'coursePeriodId' => $l['coursePeriodId'],
			'planSectionId' => $p['id'],
			'courseTitle' => $course_title( $p['courseId'] ),
			'term' => $term_name( $p['termId'] ),
			'title' => $l['title'],
			'teacher' => $teacher_name( $p['teacherId'] ),
			'period' => $period_name( $p['periodId'] ),
			'students' => isset( $roster[ $l['coursePeriodId'] ] ) ? count( $roster[ $l['coursePeriodId'] ] ) : 0,
			'changes' => $changes,
			'protected' => $l['protected'] ? $protected[ $l['coursePeriodId'] ] : [],
		];
	}

	foreach ( $kept as $cp )
	{
		$after[ $cp['coursePeriodId'] ] = $before[ $cp['coursePeriodId'] ];
	}

	$section_row = function( $cp ) use ( $roster, $protected, $teacher_name )
	{
		return [
			'coursePeriodId' => $cp['coursePeriodId'],
			'courseTitle' => $cp['courseTitle'],
			'term' => $cp['term']['title'],
			'title' => $cp['title'],
			'teacher' => $teacher_name( $cp['teacherId'] ),
			'students' => isset( $roster[ $cp['coursePeriodId'] ] ) ? count( $roster[ $cp['coursePeriodId'] ] ) : 0,
			'protected' => isset( $protected[ $cp['coursePeriodId'] ] ) ? $protected[ $cp['coursePeriodId'] ] : [],
		];
	};

	// Students losing a class (their section is deleted).
	$losing = [];

	foreach ( $deletes as $cp )
	{
		foreach ( array_keys( issetVal( $roster[ $cp['coursePeriodId'] ], [] ) ) as $student_id )
		{
			if ( ! isset( $losing[ $student_id ] ) )
			{
				$losing[ $student_id ] = $student_names[ $student_id ] + [ 'courses' => [] ];
			}

			$losing[ $student_id ]['courses'][] = $cp['courseTitle'];
		}
	}

	// Students who would get a new clash between two of their sections.
	$by_student = [];

	foreach ( $roster as $cp_id => $students )
	{
		if ( ! isset( $after[ $cp_id ] ) )
		{
			continue;
		}

		foreach ( array_keys( $students ) as $student_id )
		{
			$by_student[ $student_id ][] = $cp_id;
		}
	}

	$clashes = [];

	$clash_any = function( $ma, $mb )
	{
		foreach ( $ma as $a )
		{
			foreach ( $mb as $b )
			{
				if ( _nextPlanClash( $a, $b ) )
				{
					return true;
				}
			}
		}

		return false;
	};

	foreach ( $by_student as $student_id => $cp_ids )
	{
		$count = count( $cp_ids );

		for ( $i = 0; $i < $count; $i++ )
		{
			for ( $j = $i + 1; $j < $count; $j++ )
			{
				$a = $cp_ids[ $i ];

				$b = $cp_ids[ $j ];

				if ( $clash_any( $after[ $a ], $after[ $b ] )
					&& ! $clash_any( $before[ $a ], $before[ $b ] ) )
				{
					$clashes[] = $student_names[ $student_id ] + [
						'a' => $live[ $a ]['courseTitle'],
						'b' => $live[ $b ]['courseTitle'],
						'period' => $period_name( $after[ $a ][0]['periodId'] ),
					];
				}
			}
		}
	}

	$create_rows = array_map( function( $p ) use ( $course_title, $term_name, $teacher_name, $period_name )
	{
		return [
			'planSectionId' => $p['id'],
			'courseTitle' => $course_title( $p['courseId'] ),
			'term' => $term_name( $p['termId'] ),
			'teacher' => $teacher_name( $p['teacherId'] ),
			'period' => $period_name( $p['periodId'] ),
		];
	}, $creates );

	$settings_rows = [];

	foreach ( $settings as $course_id => $s )
	{
		unset( $s['raw'] );

		$settings_rows[] = [ 'courseId' => $course_id, 'courseTitle' => $course_title( $course_id ) ] + $s;
	}

	usort( $settings_rows, function( $a, $b )
	{
		return strcasecmp( $a['courseTitle'], $b['courseTitle'] );
	} );

	$sort = function( &$rows )
	{
		usort( $rows, function( $a, $b )
		{
			return strcasecmp( $a['courseTitle'], $b['courseTitle'] ) ?: strcasecmp( $a['term'], $b['term'] );
		} );
	};

	$sort( $create_rows );

	$sort( $update_rows );

	$delete_rows = array_map( $section_row, $deletes );

	$kept_rows = array_map( $section_row, $kept );

	$sort( $delete_rows );

	$sort( $kept_rows );

	$losing = array_values( $losing );

	usort( $losing, function( $a, $b )
	{
		return strcasecmp( $a['name'], $b['name'] );
	} );

	return [
		'blockers' => $blockers,
		'counts' => [
			'create' => count( $creates ),
			'update' => count( $matches ),
			'delete' => count( $deletes ),
			'kept' => count( $kept ),
		],
		'create' => $create_rows,
		'update' => $update_rows,
		'delete' => $delete_rows,
		'kept' => $kept_rows,
		'losing' => $losing,
		'clashes' => $clashes,
		'settings' => $settings_rows,
		// For the load itself.
		'_matches' => $matches,
		'_creates' => $creates,
		'_deletes' => $deletes,
		'_settings' => $settings,
	];
}

/**
 * Load preview
 *
 * @param int    $plan_id Plan ID.
 * @param string $token   Lock token (optional).
 *
 * @return array
 */
function NextPlanLoadPreview( $plan_id, $token = '' )
{
	NextPlanAllowed();

	$plan = _nextPlanGetRow( $plan_id );

	if ( $plan['STATUS'] !== 'draft' )
	{
		NextApiSend( 409, [ 'error' => 'plan_loaded' ] );
	}

	$analysis = _nextPlanLoadAnalyze( $plan );

	foreach ( [ '_matches', '_creates', '_deletes', '_settings' ] as $key )
	{
		unset( $analysis[ $key ] );
	}

	return [
		'plan' => _nextPlanPayload( $plan, $token ),
		'canEdit' => AllowEdit( 'Scheduling/Courses.php' ),
		'liveSections' => (int) DBGetOne( "SELECT COUNT(*) FROM course_periods
			WHERE SYEAR='" . UserSyear() . "'
			AND SCHOOL_ID='" . UserSchool() . "'" ),
	] + $analysis;
}

/**
 * Load the plan into the live schedule, all or nothing
 *
 * Then every course's sections are named "Section 1..N" in period order and
 * their titles rebuilt, and the plan is archived. The Scheduler is not run.
 *
 * @param array $body { id, token }
 *
 * @return array Summary.
 */
function NextPlanLoad( $body )
{
	NextPlanAllowed( true );

	$token = _nextPlanToken( issetVal( $body['token'], '' ) );

	$plan = _nextPlanRequireLock( (int) issetVal( $body['id'], 0 ), $token );

	$analysis = _nextPlanLoadAnalyze( $plan );

	if ( $analysis['blockers'] )
	{
		NextApiSend( 409, [ 'error' => 'plan_blocked', 'blockers' => $analysis['blockers'] ] );
	}

	$courses = [];

	foreach ( DBGet( "SELECT COURSE_ID,CREDIT_HOURS FROM courses
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" ) as $course )
	{
		$courses[ (int) $course['COURSE_ID'] ] = (string) $course['CREDIT_HOURS'];
	}

	$where = function( $cp_id )
	{
		return [
			'COURSE_PERIOD_ID' => (int) $cp_id,
			'SYEAR' => UserSyear(),
			'SCHOOL_ID' => UserSchool(),
		];
	};

	db_trans_start();

	// 1. Matched sections: updated in place, students stay.
	foreach ( $analysis['_matches'] as $match )
	{
		$p = $match['plan'];

		$l = $match['live'];

		$cp_id = $l['coursePeriodId'];

		$values = $analysis['_settings'][ $p['courseId'] ]['raw'];

		if ( $p['teacherId'] !== $l['teacherId'] )
		{
			// Attendance taken, grades posted and assignments follow the new teacher.
			CoursePeriodUpdateTeacher( $cp_id, $l['teacherId'], $p['teacherId'] );
		}

		DBUpdate( 'course_periods', [
			'TEACHER_ID' => (int) $p['teacherId'],
			'CREDITS' => DBEscapeString( issetVal( $courses[ $p['courseId'] ], '' ) ),
			'TOTAL_SEATS' => DBEscapeString( $values['TOTAL_SEATS'] ),
			'DOES_ATTENDANCE' => DBEscapeString( $values['DOES_ATTENDANCE'] ),
			'CALENDAR_ID' => DBEscapeString( $values['CALENDAR_ID'] ),
			'GRADE_SCALE_ID' => DBEscapeString( $values['GRADE_SCALE_ID'] ),
			'DOES_CLASS_RANK' => DBEscapeString( $values['DOES_CLASS_RANK'] ),
			'DOES_HONOR_ROLL' => DBEscapeString( $values['DOES_HONOR_ROLL'] ),
			'GENDER_RESTRICTION' => 'N',
		], $where( $cp_id ) );

		DBQuery( "DELETE FROM course_period_school_periods WHERE COURSE_PERIOD_ID='" . (int) $cp_id . "'" );

		DBInsert( 'course_period_school_periods', [
			'COURSE_PERIOD_ID' => (int) $cp_id,
			'PERIOD_ID' => (int) $p['periodId'],
			'DAYS' => DBEscapeString( $values['DAYS'] ),
		] );
	}

	// 2. Deleted sections (never those with grades, attendance or assignments).
	foreach ( $analysis['_deletes'] as $cp )
	{
		DBQuery( CoursePeriodDeleteSQL( $cp['coursePeriodId'] ) );
	}

	// 3. New sections; named below.
	$n = 0;

	foreach ( $analysis['_creates'] as $p )
	{
		$created = CourseExpressSectionCreate( [
			'COURSE_ID' => $p['courseId'],
			'TEACHER_ID' => $p['teacherId'],
			'PERIOD_ID' => $p['periodId'],
			'MARKING_PERIOD_ID' => $p['termId'],
			'SHORT_NAME' => 'Next ' . ( ++$n ),
			'CREDITS' => DBEscapeString( issetVal( $courses[ $p['courseId'] ], '' ) ),
			'SETTINGS' => array_map( 'DBEscapeString', $analysis['_settings'][ $p['courseId'] ]['raw'] ),
		] );

		if ( ! $created )
		{
			db_trans_rollback();

			NextApiSend( 500, [ 'error' => 'create_failed' ] );
		}
	}

	// 4. "Section 1..N" in period order, titles rebuilt.
	$renamed = _nextPlanRenumber();

	$summary = $analysis['counts'] + [ 'renamed' => $renamed ];

	DBUpdate( 'next_plans', [
		'STATUS' => 'loaded',
		'LOADED_BY' => User( 'STAFF_ID' ),
		'LOADED_AT' => DBEscapeString( date( 'Y-m-d H:i:s' ) ),
		'LOAD_SUMMARY' => DBEscapeString( json_encode( $summary ) ),
		'LOCK_STAFF_ID' => '',
		'LOCK_TOKEN' => '',
		'LOCK_AT' => '',
	], [ 'ID' => (int) $plan['ID'] ] );

	db_trans_commit();

	return [ 'loaded' => true, 'summary' => $summary ];
}

/**
 * Name the sections of every course "Section 1..N", in period order
 * (then term, then teacher), and rebuild the titles
 *
 * @return int Sections renamed or retitled.
 */
function _nextPlanRenumber()
{
	$rows = DBGet( "SELECT * FROM (SELECT cp.COURSE_PERIOD_ID,cp.COURSE_ID,cp.SHORT_NAME,cp.TITLE,
		(SELECT MIN(COALESCE(sp.SORT_ORDER,0)) FROM course_period_school_periods cpsp,school_periods sp
			WHERE cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
			AND sp.PERIOD_ID=cpsp.PERIOD_ID) AS PERIOD_SORT,
		mp.START_DATE AS TERM_START,
		s.LAST_NAME,s.FIRST_NAME
		FROM course_periods cp
		JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
		LEFT JOIN staff s ON s.STAFF_ID=cp.TEACHER_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "') x
		ORDER BY COURSE_ID,PERIOD_SORT IS NULL,PERIOD_SORT,TERM_START,LAST_NAME,FIRST_NAME,COURSE_PERIOD_ID" );

	$numbers = [];

	$changed = 0;

	foreach ( (array) $rows as $row )
	{
		$course_id = (int) $row['COURSE_ID'];

		$numbers[ $course_id ] = issetVal( $numbers[ $course_id ], 0 ) + 1;

		$short_name = sprintf( _( 'Section %d' ), $numbers[ $course_id ] );

		if ( $short_name !== $row['SHORT_NAME'] )
		{
			DBUpdate( 'course_periods', [ 'SHORT_NAME' => DBEscapeString( $short_name ) ], [
				'COURSE_PERIOD_ID' => (int) $row['COURSE_PERIOD_ID'],
			] );
		}

		$title = CourseExpressSectionTitleGenerate( $row['COURSE_PERIOD_ID'] );

		if ( $title !== '' && $title !== $row['TITLE'] )
		{
			DBUpdate( 'course_periods', [ 'TITLE' => DBEscapeString( $title ) ], [
				'COURSE_PERIOD_ID' => (int) $row['COURSE_PERIOD_ID'],
			] );
		}

		if ( $short_name !== $row['SHORT_NAME'] || ( $title !== '' && $title !== $row['TITLE'] ) )
		{
			$changed++;
		}
	}

	return $changed;
}

// One-off sections ---------------------------------------------------------------

/**
 * What the "New section" dialog of the master schedule needs
 *
 * @return array
 */
function NextSectionOptions()
{
	NextPlanAllowed();

	return [
		'canEdit' => AllowEdit( 'Scheduling/Courses.php' ),
		'courseExpress' => NextPlanCourseExpress(),
		'courses' => _nextPlanCourses(),
		'teachers' => _nextPlanTeachers(),
		'rules' => NextTeacherRules(),
	];
}

/**
 * Create one section in the live schedule, with the Course Express settings
 * of its course, named the next "Section N"
 *
 * @param array $body { courseId, termId, periodId, teacherId }
 *
 * @return array { coursePeriodId, title }
 */
function NextSectionCreate( $body )
{
	NextPlanAllowed( true );

	$ce = NextPlanCourseExpress();

	if ( ! $ce['active'] || ! $ce['defaultsSet'] )
	{
		NextApiSend( 409, [ 'error' => 'course_express', 'problems' => $ce['problems'] ] );
	}

	$course_id = (int) issetVal( $body['courseId'], 0 );

	$term_id = (int) issetVal( $body['termId'], 0 );

	$period_id = (int) issetVal( $body['periodId'], 0 );

	$teacher_id = (int) issetVal( $body['teacherId'], 0 );

	$course = DBGet( "SELECT COURSE_ID,CREDIT_HOURS FROM courses
		WHERE COURSE_ID='" . $course_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" );

	if ( ! $course )
	{
		NextApiSend( 400, [ 'error' => 'bad_course' ] );
	}

	if ( ! in_array( $term_id, array_column( _nextMasterTerms(), 'id' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_term' ] );
	}

	if ( ! in_array( $period_id, array_column( _nextMasterPeriods(), 'periodId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_period' ] );
	}

	if ( ! in_array( $teacher_id, array_column( _nextPlanTeachers(), 'staffId' ), true ) )
	{
		NextApiSend( 400, [ 'error' => 'teacher_required' ] );
	}

	$settings = _nextPlanCourseSettings( [ $course_id ] )[ $course_id ];

	if ( $settings['problems'] )
	{
		NextApiSend( 409, [ 'error' => 'course_express', 'problems' => $settings['problems'] ] );
	}

	// Next number after the highest "Section N" of the course.
	$highest = 0;

	foreach ( (array) DBGet( "SELECT SHORT_NAME FROM course_periods
		WHERE COURSE_ID='" . $course_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" ) as $row )
	{
		if ( preg_match( '/(\d+)\s*$/', (string) $row['SHORT_NAME'], $m ) )
		{
			$highest = max( $highest, (int) $m[1] );
		}
	}

	$cp_id = CourseExpressSectionCreate( [
		'COURSE_ID' => $course_id,
		'TEACHER_ID' => $teacher_id,
		'PERIOD_ID' => $period_id,
		'MARKING_PERIOD_ID' => $term_id,
		'SHORT_NAME' => sprintf( _( 'Section %d' ), $highest + 1 ),
		'CREDITS' => DBEscapeString( (string) $course[1]['CREDIT_HOURS'] ),
		'SETTINGS' => array_map( 'DBEscapeString', $settings['raw'] ),
	] );

	if ( ! $cp_id )
	{
		NextApiSend( 500, [ 'error' => 'create_failed' ] );
	}

	return [
		'coursePeriodId' => (int) $cp_id,
		'title' => DBGetOne( "SELECT TITLE FROM course_periods WHERE COURSE_PERIOD_ID='" . (int) $cp_id . "'" ),
	];
}
