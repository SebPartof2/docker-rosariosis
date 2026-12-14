<?php
/**
 * Graduation requirements (admin): credit groups, course tags, diploma plans,
 * the plan each student follows, and each student's audit against a plan
 *
 * Credits come from RosarioSIS itself: posted grades (student_report_card_grades,
 * CREDIT_EARNED), including transfer and older grades typed in Grades > Edit
 * Report Card Grades. Courses the student is scheduled in now count as in progress
 * for the credits not posted yet, and so do requested courses (Scheduling >
 * Requests, this school year and later) the student is not scheduled in, for the
 * course's credit hours.
 *
 * - A section's credits are counted once: RosarioSIS splits them across the
 *   marking periods that post grades (credit(): a 1.0 full year course earns 0.25
 *   a quarter). The year grade wins, else each semester grade, else that
 *   semester's quarter grades. Progress periods never count.
 * - A course's credit group, tags and "repeatable" are set on the course. Courses
 *   get a new ID each school year (rollover): a course without its own settings
 *   takes those of the same course in an earlier year, else a later one
 *   (courses.ROLLOVER_ID). Grades without a course of this school (transfer,
 *   older grades, other schools) take the settings of the school's course with
 *   the same title, else the group whose code or title is their Credit Category.
 * - Retaking a course that is not repeatable (same rollover chain, or same
 *   title): only the attempt with the most credits counts, earned credits first.
 * - A group requirement takes courses of its groups, a tag requirement courses
 *   with one of its tags; each credit serves one requirement. Credits are spread to
 *   cover as many required credits as possible (_nextGradFlow()): a course that
 *   fits two requirements goes where it is needed, and a course taken later can
 *   take its place so it fills another. Earned credits first, then in progress;
 *   plan order only breaks ties. Credits no requirement took go to Electives (if
 *   the plan has one), else count only toward the total. Subrequirements (by tag)
 *   are checked on their requirement's courses, its credits and those beyond it;
 *   one course's credits serve one subrequirement.
 * - Status follows the student's grade level (the plan's pace): in the plan's
 *   final year, behind when a requirement stays short even if every current class
 *   is passed; before it, behind when credits earned and in progress stay under
 *   the credits expected by the end of the student's grade (the plan's checkpoint
 *   for that grade, else an even share of the total per year).
 *
 * Permissions: Students > Student Info and Grades > Student Grades to see audits;
 * editing Grades > Grading Scales for groups, tags, course settings and plans;
 * editing Students > Student Info to assign plans. Everything is per school.
 *
 * @package Next plugin
 */

/**
 * Create the graduation tables when missing
 */
function NextGradInstall()
{
	static $done = false;

	if ( $done )
	{
		return;
	}

	$done = true;

	if ( ! DBGetOne( "SELECT 1 WHERE to_regclass('next_grad_students') IS NOT NULL" ) )
	{
		DBQuery( file_get_contents( __DIR__ . '/../graduation.sql' ) );

		return;
	}

	// Added later: the plan's pace (status by grade level).
	if ( ! DBGetOne( "SELECT 1 FROM information_schema.columns
		WHERE table_name='next_grad_plans' AND column_name='pace'" ) )
	{
		DBQuery( "ALTER TABLE next_grad_plans ADD COLUMN pace text" );
	}
}

/**
 * Admins allowed to see audits; setup and assign need edit rights
 *
 * @param string $need view, setup or assign.
 */
function NextGradAllowed( $need = 'view' )
{
	$can = _nextGradCan();

	if ( ! $can['view']
		|| ( $need === 'setup' && ! $can['setup'] )
		|| ( $need === 'assign' && ! $can['assign'] ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	NextGradInstall();
}

/**
 * What the admin may do
 *
 * @return array { view, setup, assign }
 */
function _nextGradCan()
{
	$view = AllowUse( 'Students/Student.php' ) && AllowUse( 'Grades/StudentGrades.php' );

	return [
		'view' => $view,
		'setup' => $view && AllowEdit( 'Grades/ReportCardGrades.php' ),
		'assign' => $view && AllowEdit( 'Students/Student.php' ),
	];
}

/**
 * IDs from ',1,2,' or an array
 *
 * @param mixed $value Value.
 *
 * @return int[]
 */
function _nextGradIds( $value )
{
	$ids = is_array( $value ) ? $value : explode( ',', (string) $value );

	return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
}

/**
 * Credits from the JSON body: 0 to $max, 2 decimals, else null
 *
 * @param mixed $value Value.
 * @param float $max   Maximum.
 *
 * @return float|null
 */
function _nextGradCredits( $value, $max = 200 )
{
	if ( ! is_numeric( $value ) )
	{
		return null;
	}

	$credits = round( (float) $value, 2 );

	return $credits >= 0 && $credits <= $max ? $credits : null;
}

/**
 * Credit groups of the school
 *
 * @return array [ { id, title, code } ]
 */
function _nextGradGroups()
{
	return array_values( array_map( function( $row )
	{
		return [ 'id' => (int) $row['ID'], 'title' => $row['TITLE'], 'code' => (string) $row['CODE'] ];
	}, (array) DBGet( "SELECT ID,TITLE,CODE FROM next_grad_groups
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,ID" ) ) );
}

/**
 * Course tags of the school
 *
 * @return array [ { id, title } ]
 */
function _nextGradTags()
{
	return array_values( array_map( function( $row )
	{
		return [ 'id' => (int) $row['ID'], 'title' => $row['TITLE'] ];
	}, (array) DBGet( "SELECT ID,TITLE FROM next_grad_tags
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,ID" ) ) );
}

/**
 * Plans of the school, requirements decoded
 *
 * @param int $id Plan ID, 0 for all.
 *
 * @return array [ id => plan ]
 */
function _nextGradPlans( $id = 0 )
{
	$plans = [];

	$rows = DBGet( "SELECT p.ID,p.TITLE,p.DESCRIPTION,p.TOTAL_CREDITS,p.REQUIREMENTS,p.PACE,p.UPDATED_AT,
		(SELECT COUNT(1) FROM next_grad_students gs WHERE gs.PLAN_ID=p.ID) AS STUDENTS
		FROM next_grad_plans p
		WHERE p.SCHOOL_ID='" . UserSchool() . "'" .
		( $id ? " AND p.ID='" . (int) $id . "'" : '' ) . "
		ORDER BY LOWER(p.TITLE),p.ID" );

	foreach ( (array) $rows as $row )
	{
		$requirements = json_decode( (string) $row['REQUIREMENTS'], true );

		$plans[ (int) $row['ID'] ] = [
			'id' => (int) $row['ID'],
			'title' => $row['TITLE'],
			'description' => (string) $row['DESCRIPTION'],
			'totalCredits' => (float) $row['TOTAL_CREDITS'],
			'requirements' => is_array( $requirements ) ? $requirements : [],
			'pace' => _nextGradPaceClean( json_decode( (string) $row['PACE'], true ), false ),
			'students' => (int) $row['STUDENTS'],
			'updatedAt' => $row['UPDATED_AT'],
		];
	}

	return $plans;
}

/**
 * Plan of the school, else 404
 *
 * @param int $id Plan ID.
 *
 * @return array
 */
function _nextGradPlan( $id )
{
	$plans = $id ? _nextGradPlans( $id ) : [];

	if ( ! $plans )
	{
		NextApiSend( 404, [ 'error' => 'plan_not_found' ] );
	}

	return reset( $plans );
}

/**
 * Grade levels of the school, in order
 *
 * @return array [ ID => { id, title, shortName } ]
 */
function _nextGradGradeLevels()
{
	static $levels = null;

	if ( $levels === null )
	{
		$levels = [];

		foreach ( (array) DBGet( "SELECT ID,TITLE,SHORT_NAME FROM school_gradelevels
			WHERE SCHOOL_ID='" . UserSchool() . "'
			ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" ) as $row )
		{
			$levels[ (int) $row['ID'] ] = [ 'id' => (int) $row['ID'], 'title' => $row['TITLE'], 'shortName' => (string) $row['SHORT_NAME'] ];
		}
	}

	return $levels;
}

/**
 * A plan's pace, checked: final grade level, years, credits expected by the end of grades
 *
 * @param mixed $pace   { finalGradeId, years, checkpoints: { grade ID: credits } }
 * @param bool  $strict Answer 400 on a bad value (saving), else drop it (reading).
 *
 * @return array { finalGradeId: ID or null (the last grade level), years, checkpoints }
 */
function _nextGradPaceClean( $pace, $strict = true )
{
	$pace = is_array( $pace ) ? $pace : [];

	$levels = _nextGradGradeLevels();

	$bad = function( $field ) use ( $strict )
	{
		if ( $strict )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => $field ] );
		}
	};

	$final_id = (int) issetVal( $pace['finalGradeId'], 0 );

	if ( $final_id && ! isset( $levels[ $final_id ] ) )
	{
		$bad( 'finalGradeId' );

		$final_id = 0;
	}

	$years = (int) issetVal( $pace['years'], 4 );

	if ( $years < 1 || $years > 8 )
	{
		$bad( 'years' );

		$years = 4;
	}

	$checkpoints = [];

	foreach ( (array) issetVal( $pace['checkpoints'], [] ) as $grade_id => $credits )
	{
		if ( $credits === null || $credits === '' )
		{
			continue;
		}

		$credits = _nextGradCredits( $credits );

		if ( ! isset( $levels[ (int) $grade_id ] ) || $credits === null )
		{
			$bad( 'checkpoints' );

			continue;
		}

		$checkpoints[ (string) (int) $grade_id ] = $credits;
	}

	return [
		'finalGradeId' => $final_id ?: null,
		'years' => $years,
		'checkpoints' => (object) $checkpoints,
	];
}

/**
 * Where a student of a grade level is in a plan
 *
 * @param array    $plan     Plan (_nextGradPlans()).
 * @param int|null $grade_id Student's grade level; null: unknown (judged as in the final year).
 *
 * @return array { year, years, final, gradeId, grade, finalGrade, expected (null in the final year) }
 */
function _nextGradPace( $plan, $grade_id )
{
	$levels = _nextGradGradeLevels();

	$order = array_flip( array_keys( $levels ) );

	$pace = $plan['pace'];

	$years = $pace['years'];

	$final_id = $pace['finalGradeId'] && isset( $order[ $pace['finalGradeId'] ] ) ?
		$pace['finalGradeId'] :
		( $levels ? array_key_last( $levels ) : 0 );

	$year = $years;

	if ( $grade_id && isset( $order[ $grade_id ] ) && isset( $order[ $final_id ] ) )
	{
		$year = min( $years, $years - ( $order[ $final_id ] - $order[ $grade_id ] ) );
	}

	$final = $year >= $years;

	$expected = null;

	if ( ! $final )
	{
		$checkpoints = (array) $pace['checkpoints'];

		$expected = isset( $checkpoints[ (string) $grade_id ] ) ?
			(float) $checkpoints[ (string) $grade_id ] :
			round( max( 0, $plan['totalCredits'] * $year / $years ), 2 );
	}

	return [
		'year' => $year,
		'years' => $years,
		'final' => $final,
		'gradeId' => $grade_id ?: null,
		'grade' => $grade_id && isset( $levels[ $grade_id ] ) ? $levels[ $grade_id ]['shortName'] : null,
		'finalGrade' => isset( $levels[ $final_id ] ) ? $levels[ $final_id ]['shortName'] : null,
		'expected' => $expected,
	];
}

/**
 * Courses of the school (all years): rollover links and their own settings
 *
 * @return array { prev: [ id => rollover id ], next: [ rollover id => id ], own: [ id => settings ],
 *                 title: [ lowercase title => latest course ID ] }
 */
function _nextGradCourseIndex()
{
	static $index = null;

	if ( $index !== null )
	{
		return $index;
	}

	$index = [ 'prev' => [], 'next' => [], 'own' => [], 'title' => [] ];

	foreach ( (array) DBGet( "SELECT COURSE_ID,ROLLOVER_ID,TITLE FROM courses
		WHERE SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SYEAR,COURSE_ID" ) as $row )
	{
		$id = (int) $row['COURSE_ID'];

		$index['title'][ mb_strtolower( trim( ParseMLField( $row['TITLE'] ) ) ) ] = $id;

		$rollover_id = (int) $row['ROLLOVER_ID'];

		$index['prev'][ $id ] = $rollover_id;

		if ( $rollover_id )
		{
			$index['next'][ $rollover_id ] = $id;
		}
	}

	foreach ( (array) DBGet( "SELECT COURSE_ID,GROUP_ID,TAG_IDS,REPEATABLE FROM next_grad_courses
		WHERE SCHOOL_ID='" . UserSchool() . "'" ) as $row )
	{
		$index['own'][ (int) $row['COURSE_ID'] ] = [
			'groupId' => $row['GROUP_ID'] ? (int) $row['GROUP_ID'] : null,
			'tagIds' => _nextGradIds( $row['TAG_IDS'] ),
			'repeatable' => $row['REPEATABLE'] === 'Y',
		];
	}

	return $index;
}

/**
 * First course of a course's rollover chain: the same course in every year
 *
 * @param int $course_id Course ID.
 *
 * @return int
 */
function _nextGradCourseRoot( $course_id )
{
	$index = _nextGradCourseIndex();

	$id = (int) $course_id;

	for ( $i = 0; $i < 100 && ! empty( $index['prev'][ $id ] ) && isset( $index['prev'][ $index['prev'][ $id ] ] ); $i++ )
	{
		$id = $index['prev'][ $id ];
	}

	return $id;
}

/**
 * A course's settings: its own, else the same course's in an earlier year, else in a later one
 *
 * @param int $course_id Course ID.
 *
 * @return array|null { groupId, tagIds, repeatable, mapped, inherited }; null when not a course of the school.
 */
function _nextGradCourseSettings( $course_id )
{
	$index = _nextGradCourseIndex();

	$course_id = (int) $course_id;

	if ( ! isset( $index['prev'][ $course_id ] ) )
	{
		return null;
	}

	if ( isset( $index['own'][ $course_id ] ) )
	{
		return $index['own'][ $course_id ] + [ 'mapped' => true, 'inherited' => false ];
	}

	foreach ( [ 'prev', 'next' ] as $way )
	{
		$id = $course_id;

		for ( $i = 0; $i < 100; $i++ )
		{
			$id = isset( $index[ $way ][ $id ] ) ? (int) $index[ $way ][ $id ] : 0;

			if ( ! $id )
			{
				break;
			}

			if ( isset( $index['own'][ $id ] ) )
			{
				return $index['own'][ $id ] + [ 'mapped' => true, 'inherited' => true ];
			}
		}
	}

	return [ 'groupId' => null, 'tagIds' => [], 'repeatable' => false, 'mapped' => false, 'inherited' => false ];
}

/**
 * Setup page: groups, tags, plans, this year's courses with their settings
 *
 * @return array
 */
function NextGradSetup()
{
	NextGradAllowed();

	$courses_RET = DBGet( "SELECT c.COURSE_ID,c.TITLE,c.SHORT_NAME,c.SUBJECT_ID,cs.TITLE AS SUBJECT,
		(SELECT MAX(cp.CREDITS) FROM course_periods cp WHERE cp.COURSE_ID=c.COURSE_ID) AS CREDITS,
		(SELECT COUNT(1) FROM course_periods cp WHERE cp.COURSE_ID=c.COURSE_ID) AS SECTIONS
		FROM courses c
		LEFT JOIN course_subjects cs ON cs.SUBJECT_ID=c.SUBJECT_ID
		WHERE c.SYEAR='" . UserSyear() . "'
		AND c.SCHOOL_ID='" . UserSchool() . "'
		ORDER BY cs.SORT_ORDER IS NULL,cs.SORT_ORDER,cs.TITLE,c.TITLE" );

	$courses = [];

	$subjects = [];

	foreach ( (array) $courses_RET as $row )
	{
		$settings = _nextGradCourseSettings( $row['COURSE_ID'] );

		$subject_id = (int) $row['SUBJECT_ID'];

		if ( ! isset( $subjects[ $subject_id ] ) )
		{
			$subjects[ $subject_id ] = [ 'id' => $subject_id, 'title' => $row['SUBJECT'] !== null ? ParseMLField( $row['SUBJECT'] ) : '' ];
		}

		$courses[] = [
			'courseId' => (int) $row['COURSE_ID'],
			'title' => ParseMLField( $row['TITLE'] ),
			'shortName' => (string) $row['SHORT_NAME'],
			'subjectId' => $subject_id,
			'credits' => $row['CREDITS'] !== null ? (float) $row['CREDITS'] : null,
			'sections' => (int) $row['SECTIONS'],
		] + $settings;
	}

	$can = _nextGradCan();

	return [
		'groups' => _nextGradGroups(),
		'tags' => _nextGradTags(),
		'plans' => array_values( array_map( function( $plan )
		{
			return [
				'id' => $plan['id'],
				'title' => $plan['title'],
				'description' => $plan['description'],
				'totalCredits' => $plan['totalCredits'],
				'requirements' => count( $plan['requirements'] ),
				'students' => $plan['students'],
			];
		}, _nextGradPlans() ) ),
		'subjects' => array_values( $subjects ),
		'gradeLevels' => array_values( _nextGradGradeLevels() ),
		'courses' => $courses,
		'canSetup' => $can['setup'],
		'canAssign' => $can['assign'],
	];
}

/**
 * Save the credit groups and/or the tags: the whole list, in order
 *
 * A group or tag left out is deleted: courses lose it, plans drop it.
 *
 * @param array $body { groups?: [ { id?, title, code } ], tags?: [ { id?, title } ] }
 *
 * @return array NextGradSetup()
 */
function NextGradListsSave( $body )
{
	NextGradAllowed( 'setup' );

	$lists = [];

	foreach ( [ 'groups' => 'next_grad_groups', 'tags' => 'next_grad_tags' ] as $key => $table )
	{
		if ( ! isset( $body[ $key ] ) )
		{
			continue;
		}

		if ( ! is_array( $body[ $key ] ) || count( $body[ $key ] ) > 200 )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => $key ] );
		}

		$existing = array_map( 'intval', array_column( (array) DBGet( "SELECT ID FROM " . $table . "
			WHERE SCHOOL_ID='" . UserSchool() . "'" ), 'ID' ) );

		$items = [];

		$titles = [];

		foreach ( $body[ $key ] as $item )
		{
			$id = isset( $item['id'] ) ? (int) $item['id'] : 0;

			$title = trim( strip_tags( (string) issetVal( $item['title'], '' ) ) );

			$code = $key === 'groups' ? trim( strip_tags( (string) issetVal( $item['code'], '' ) ) ) : '';

			if ( $title === ''
				|| ( $id && ! in_array( $id, $existing, true ) ) )
			{
				NextApiSend( 400, [ 'error' => 'bad_field', 'field' => $key ] );
			}

			$lower = mb_strtolower( $title );

			if ( isset( $titles[ $lower ] ) )
			{
				NextApiSend( 400, [ 'error' => 'duplicate_title', 'field' => $key, 'title' => $title ] );
			}

			$titles[ $lower ] = true;

			$items[] = [ 'id' => $id, 'title' => $title, 'code' => $code ];
		}

		$lists[ $key ] = [ 'table' => $table, 'items' => $items, 'existing' => $existing ];
	}

	db_trans_start();

	foreach ( $lists as $key => $list )
	{
		$keep = [];

		foreach ( $list['items'] as $sort => $item )
		{
			$columns = [
				'TITLE' => NextApiText( $item['title'], 100 ),
				'SORT_ORDER' => $sort + 1,
			];

			if ( $key === 'groups' )
			{
				// Matches student_report_card_grades.CREDIT_CATEGORY, varchar(10).
				$columns['CODE'] = NextApiText( $item['code'], 10 );
			}

			if ( $item['id'] )
			{
				DBUpdate( $list['table'], $columns, [ 'ID' => $item['id'] ] );

				$keep[] = $item['id'];
			}
			else
			{
				DBInsert( $list['table'], $columns + [ 'SCHOOL_ID' => UserSchool() ] );
			}
		}

		$gone = array_diff( $list['existing'], $keep );

		if ( $gone )
		{
			// Groups: courses lose it (ON DELETE SET NULL). Tags: strip them below.
			DBQuery( "DELETE FROM " . $list['table'] . " WHERE ID IN (" . implode( ',', $gone ) . ")" );

			_nextGradForget( $key, $gone );
		}
	}

	db_trans_commit();

	return NextGradSetup();
}

/**
 * Remove deleted groups or tags from course settings and plans
 *
 * @param string $key groups or tags.
 * @param int[]  $ids IDs.
 */
function _nextGradForget( $key, $ids )
{
	if ( $key === 'tags' )
	{
		foreach ( (array) DBGet( "SELECT COURSE_ID,TAG_IDS FROM next_grad_courses
			WHERE SCHOOL_ID='" . UserSchool() . "'
			AND TAG_IDS IS NOT NULL" ) as $row )
		{
			$tag_ids = array_diff( _nextGradIds( $row['TAG_IDS'] ), $ids );

			DBQuery( "UPDATE next_grad_courses
				SET TAG_IDS='" . ( $tag_ids ? ',' . implode( ',', $tag_ids ) . ',' : '' ) . "'
				WHERE COURSE_ID='" . (int) $row['COURSE_ID'] . "'" );
		}
	}

	foreach ( _nextGradPlans() as $plan )
	{
		$requirements = $plan['requirements'];

		foreach ( $requirements as &$requirement )
		{
			if ( $key === 'groups' )
			{
				$requirement['groupIds'] = array_values( array_diff( _nextGradIds( issetVal( $requirement['groupIds'], [] ) ), $ids ) );

				continue;
			}

			$requirement['tagIds'] = array_values( array_diff( _nextGradIds( issetVal( $requirement['tagIds'], [] ) ), $ids ) );

			foreach ( $requirement['subs'] as &$sub )
			{
				$sub['tagIds'] = array_values( array_diff( _nextGradIds( issetVal( $sub['tagIds'], [] ) ), $ids ) );
			}

			unset( $sub );
		}

		unset( $requirement );

		if ( $requirements !== $plan['requirements'] )
		{
			DBQuery( "UPDATE next_grad_plans
				SET REQUIREMENTS='" . DBEscapeString( json_encode( $requirements ) ) . "'
				WHERE ID='" . (int) $plan['id'] . "'" );
		}
	}
}

/**
 * Save course settings (this school year's courses)
 *
 * @param array $body { courses: [ { courseId, groupId, tagIds, repeatable, inherit? } ] }
 *                    inherit: drop the course's own settings, take the same course's in another year.
 *
 * @return array NextGradSetup()
 */
function NextGradCoursesSave( $body )
{
	NextGradAllowed( 'setup' );

	$courses = issetVal( $body['courses'] );

	if ( ! is_array( $courses ) || ! $courses || count( $courses ) > 2000 )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'courses' ] );
	}

	$valid_courses = array_flip( array_map( 'intval', array_column( (array) DBGet( "SELECT COURSE_ID FROM courses
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" ), 'COURSE_ID' ) ) );

	$groups = array_flip( array_column( _nextGradGroups(), 'id' ) );

	$tags = array_flip( array_column( _nextGradTags(), 'id' ) );

	$rows = [];

	foreach ( $courses as $course )
	{
		$course_id = (int) issetVal( $course['courseId'], 0 );

		$group_id = isset( $course['groupId'] ) ? (int) $course['groupId'] : 0;

		$tag_ids = _nextGradIds( issetVal( $course['tagIds'], [] ) );

		if ( ! isset( $valid_courses[ $course_id ] )
			|| ( $group_id && ! isset( $groups[ $group_id ] ) )
			|| array_diff_key( array_flip( $tag_ids ), $tags ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'courses', 'courseId' => $course_id ] );
		}

		$rows[ $course_id ] = [
			'inherit' => ! empty( $course['inherit'] ),
			'group' => $group_id ? "'" . $group_id . "'" : 'NULL',
			'tags' => $tag_ids ? "'," . implode( ',', $tag_ids ) . ",'" : 'NULL',
			'repeatable' => ! empty( $course['repeatable'] ) ? "'Y'" : 'NULL',
		];
	}

	db_trans_start();

	foreach ( $rows as $course_id => $row )
	{
		DBQuery( "DELETE FROM next_grad_courses WHERE COURSE_ID='" . (int) $course_id . "'" );

		if ( $row['inherit'] )
		{
			continue;
		}

		DBQuery( "INSERT INTO next_grad_courses (COURSE_ID,SCHOOL_ID,GROUP_ID,TAG_IDS,REPEATABLE,UPDATED_BY,UPDATED_AT)
			VALUES ('" . (int) $course_id . "','" . UserSchool() . "'," . $row['group'] . "," . $row['tags'] . "," .
			$row['repeatable'] . ",'" . (int) User( 'STAFF_ID' ) . "',CURRENT_TIMESTAMP)" );
	}

	db_trans_commit();

	return NextGradSetup();
}

/**
 * A plan, for the plan editor
 *
 * @param int $id Plan ID.
 *
 * @return array { plan, groups, tags, canSetup }
 */
function NextGradPlanGet( $id )
{
	NextGradAllowed();

	$can = _nextGradCan();

	return [
		'plan' => _nextGradPlan( $id ),
		'groups' => _nextGradGroups(),
		'tags' => _nextGradTags(),
		'gradeLevels' => array_values( _nextGradGradeLevels() ),
		'canSetup' => $can['setup'],
	];
}

/**
 * Create or save a plan
 *
 * Rules: a group serves one requirement; at most one Electives requirement;
 * a subrequirement needs at least one tag.
 *
 * @param array $body { id?, title, description, totalCredits, requirements, pace }
 *
 * @return array { plan }
 */
function NextGradPlanSave( $body )
{
	NextGradAllowed( 'setup' );

	$id = (int) issetVal( $body['id'], 0 );

	if ( $id )
	{
		_nextGradPlan( $id );
	}

	$title = trim( strip_tags( (string) issetVal( $body['title'], '' ) ) );

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'title_required' ] );
	}

	$total = _nextGradCredits( issetVal( $body['totalCredits'], 0 ) );

	if ( $total === null )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'totalCredits' ] );
	}

	$requirements = _nextGradRequirementsClean( issetVal( $body['requirements'], [] ) );

	$pace = _nextGradPaceClean( issetVal( $body['pace'], [] ) );

	$columns = [
		'TITLE' => NextApiText( $title, 100 ),
		'DESCRIPTION' => NextApiText( (string) issetVal( $body['description'], '' ), 2000 ),
		'TOTAL_CREDITS' => $total,
		'REQUIREMENTS' => DBEscapeString( json_encode( $requirements ) ),
		'PACE' => DBEscapeString( json_encode( $pace ) ),
		'UPDATED_BY' => User( 'STAFF_ID' ),
	];

	if ( $id )
	{
		DBUpdate( 'next_grad_plans', $columns, [ 'ID' => $id ] );
	}
	else
	{
		$id = (int) DBInsert( 'next_grad_plans', $columns + [
			'SCHOOL_ID' => UserSchool(),
			'CREATED_BY' => User( 'STAFF_ID' ),
		], 'id' );
	}

	DBQuery( "UPDATE next_grad_plans SET UPDATED_AT=CURRENT_TIMESTAMP WHERE ID='" . (int) $id . "'" );

	return [ 'plan' => _nextGradPlan( $id ) ];
}

/**
 * Requirements from the JSON body, checked
 *
 * @param mixed $requirements Requirements.
 *
 * @return array
 */
function _nextGradRequirementsClean( $requirements )
{
	$bad = function( $field, $extra = [] )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => $field ] + $extra );
	};

	if ( ! is_array( $requirements ) || count( $requirements ) > 50 )
	{
		$bad( 'requirements' );
	}

	$groups = array_flip( array_column( _nextGradGroups(), 'id' ) );

	$tags = array_flip( array_column( _nextGradTags(), 'id' ) );

	$used_groups = [];

	$used_ids = [];

	$electives = false;

	$clean = [];

	$req_id = function( $value ) use ( &$used_ids )
	{
		$id = is_string( $value ) && preg_match( '/^[A-Za-z0-9_-]{1,24}$/', $value ) && ! isset( $used_ids[ $value ] ) ?
			$value : 'r' . bin2hex( random_bytes( 5 ) );

		$used_ids[ $id ] = true;

		return $id;
	};

	foreach ( $requirements as $index => $requirement )
	{
		$title = trim( strip_tags( (string) issetVal( $requirement['title'], '' ) ) );

		$kind = issetVal( $requirement['kind'], 'groups' );

		$credits = _nextGradCredits( issetVal( $requirement['credits'] ) );

		if ( $title === '' || ! in_array( $kind, [ 'groups', 'tags', 'electives' ], true ) || ! $credits )
		{
			$bad( 'requirements', [ 'index' => $index ] );
		}

		$group_ids = $kind === 'groups' ? _nextGradIds( issetVal( $requirement['groupIds'], [] ) ) : [];

		if ( $kind === 'groups' && ! $group_ids )
		{
			NextApiSend( 400, [ 'error' => 'requirement_needs_group', 'index' => $index ] );
		}

		$req_tag_ids = $kind === 'tags' ? _nextGradIds( issetVal( $requirement['tagIds'], [] ) ) : [];

		if ( $kind === 'tags' && ! $req_tag_ids )
		{
			NextApiSend( 400, [ 'error' => 'requirement_needs_tag', 'index' => $index ] );
		}

		if ( array_diff_key( array_flip( $req_tag_ids ), $tags ) )
		{
			$bad( 'requirements', [ 'index' => $index ] );
		}

		foreach ( $group_ids as $group_id )
		{
			if ( ! isset( $groups[ $group_id ] ) )
			{
				$bad( 'requirements', [ 'index' => $index ] );
			}

			if ( isset( $used_groups[ $group_id ] ) )
			{
				NextApiSend( 400, [ 'error' => 'group_used_twice', 'index' => $index, 'groupId' => $group_id ] );
			}

			$used_groups[ $group_id ] = true;
		}

		if ( $kind === 'electives' )
		{
			if ( $electives )
			{
				NextApiSend( 400, [ 'error' => 'electives_twice', 'index' => $index ] );
			}

			$electives = true;
		}

		$subs = issetVal( $requirement['subs'], [] );

		if ( ! is_array( $subs ) || count( $subs ) > 20 )
		{
			$bad( 'requirements', [ 'index' => $index ] );
		}

		$clean_subs = [];

		foreach ( $subs as $sub )
		{
			$sub_title = trim( strip_tags( (string) issetVal( $sub['title'], '' ) ) );

			$sub_credits = _nextGradCredits( issetVal( $sub['credits'] ) );

			$tag_ids = _nextGradIds( issetVal( $sub['tagIds'], [] ) );

			if ( $sub_title === '' || ! $sub_credits || array_diff_key( array_flip( $tag_ids ), $tags ) )
			{
				$bad( 'requirements', [ 'index' => $index ] );
			}

			if ( ! $tag_ids )
			{
				NextApiSend( 400, [ 'error' => 'subrequirement_needs_tag', 'index' => $index ] );
			}

			$clean_subs[] = [
				'id' => $req_id( issetVal( $sub['id'] ) ),
				'title' => mb_substr( $sub_title, 0, 100 ),
				'credits' => $sub_credits,
				'tagIds' => $tag_ids,
			];
		}

		$clean[] = [
			'id' => $req_id( issetVal( $requirement['id'] ) ),
			'title' => mb_substr( $title, 0, 100 ),
			'kind' => $kind,
			'credits' => $credits,
			'groupIds' => $group_ids,
			'tagIds' => $req_tag_ids,
			'subs' => $clean_subs,
		];
	}

	return $clean;
}

/**
 * Delete a plan; its students are left with no plan
 *
 * @param array $body { id }
 *
 * @return array
 */
function NextGradPlanDelete( $body )
{
	NextGradAllowed( 'setup' );

	$plan = _nextGradPlan( (int) issetVal( $body['id'], 0 ) );

	DBQuery( "DELETE FROM next_grad_plans WHERE ID='" . (int) $plan['id'] . "'" );

	return [ 'deleted' => true, 'students' => $plan['students'] ];
}

/**
 * Students enrolled in the school today, with their plan and credit summary
 *
 * @param int    $grade_id Grade level ID, 0 for all.
 * @param int    $plan_id  Plan ID, -1 for students with no plan, 0 for all.
 * @param string $query    Name words or student ID.
 *
 * @return array
 */
function NextGradStudents( $grade_id, $plan_id, $query )
{
	NextGradAllowed();

	$where = '';

	foreach ( preg_split( '/[\s,]+/u', mb_strtolower( trim( mb_substr( $query, 0, 100 ) ) ) ) as $word )
	{
		if ( $word === '' )
		{
			continue;
		}

		$like = DBEscapeString( addcslashes( $word, '\\%_' ) );

		$where .= " AND (LOWER(s.FIRST_NAME) LIKE '%" . $like . "%'
			OR LOWER(s.LAST_NAME) LIKE '%" . $like . "%'" .
			( ctype_digit( $word ) && strlen( $word ) < 10 ? " OR s.STUDENT_ID='" . (int) $word . "'" : '' ) . ")";
	}

	if ( $grade_id )
	{
		$where .= " AND ssm.GRADE_ID='" . (int) $grade_id . "'";
	}

	if ( $plan_id > 0 )
	{
		$where .= " AND gs.PLAN_ID='" . (int) $plan_id . "'";
	}
	elseif ( $plan_id < 0 )
	{
		$where .= " AND gs.PLAN_ID IS NULL";
	}

	$students_RET = DBGet( "SELECT s.STUDENT_ID,s.FIRST_NAME,s.LAST_NAME,s.MIDDLE_NAME,s.NAME_SUFFIX,
		gl.SHORT_NAME AS GRADE_SHORT,ssm.GRADE_ID,gs.PLAN_ID
		FROM students s
		JOIN student_enrollment ssm ON ssm.STUDENT_ID=s.STUDENT_ID
			AND ssm.SYEAR='" . UserSyear() . "'
			AND ssm.SCHOOL_ID='" . UserSchool() . "'
			AND ssm.START_DATE<='" . DBDate() . "'
			AND (ssm.END_DATE IS NULL OR ssm.END_DATE>='" . DBDate() . "')
		LEFT JOIN school_gradelevels gl ON gl.ID=ssm.GRADE_ID
		LEFT JOIN next_grad_students gs ON gs.STUDENT_ID=s.STUDENT_ID
			AND gs.SCHOOL_ID='" . UserSchool() . "'
		WHERE TRUE" . $where . "
		ORDER BY gl.SORT_ORDER IS NULL,gl.SORT_ORDER,LOWER(s.LAST_NAME),LOWER(s.FIRST_NAME),s.STUDENT_ID
		LIMIT 2000" );

	$plans = _nextGradPlans();

	$assigned = [];

	$grades = [];

	foreach ( (array) $students_RET as $row )
	{
		$assigned[ (int) $row['STUDENT_ID'] ] = $row['PLAN_ID'] ? (int) $row['PLAN_ID'] : 0;

		$grades[ (int) $row['STUDENT_ID'] ] = $row['GRADE_ID'] ? (int) $row['GRADE_ID'] : null;
	}

	$summaries = _nextGradSummaries( $assigned, $plans, $grades );

	$can = _nextGradCan();

	return [
		'gradeLevels' => array_values( array_map( function( $row )
		{
			return [ 'id' => (int) $row['ID'], 'title' => $row['TITLE'], 'shortName' => $row['SHORT_NAME'] ];
		}, (array) DBGet( "SELECT ID,TITLE,SHORT_NAME FROM school_gradelevels
			WHERE SCHOOL_ID='" . UserSchool() . "'
			ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" ) ) ),
		'plans' => array_values( array_map( function( $plan )
		{
			return [ 'id' => $plan['id'], 'title' => $plan['title'], 'totalCredits' => $plan['totalCredits'] ];
		}, $plans ) ),
		'students' => array_values( array_map( function( $row ) use ( $summaries )
		{
			$student_id = (int) $row['STUDENT_ID'];

			return [
				'studentId' => $student_id,
				'firstName' => $row['FIRST_NAME'],
				'middleName' => (string) $row['MIDDLE_NAME'],
				'lastName' => $row['LAST_NAME'],
				'nameSuffix' => (string) $row['NAME_SUFFIX'],
				'grade' => $row['GRADE_SHORT'],
				'planId' => $row['PLAN_ID'] ? (int) $row['PLAN_ID'] : null,
			] + $summaries[ $student_id ];
		}, (array) $students_RET ) ),
		'canAssign' => $can['assign'],
	];
}

/**
 * Assign a plan to students, or take their plan away
 *
 * @param array $body { studentIds, planId: ID or null }
 *
 * @return array { assigned }
 */
function NextGradAssign( $body )
{
	NextGradAllowed( 'assign' );

	$student_ids = _nextGradIds( issetVal( $body['studentIds'], [] ) );

	if ( ! $student_ids || count( $student_ids ) > 2000 )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'studentIds' ] );
	}

	$plan_id = (int) issetVal( $body['planId'], 0 );

	if ( $plan_id )
	{
		_nextGradPlan( $plan_id );
	}

	$enrolled = array_map( 'intval', array_column( (array) DBGet( "SELECT DISTINCT STUDENT_ID FROM student_enrollment
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		AND STUDENT_ID IN (" . implode( ',', $student_ids ) . ")" ), 'STUDENT_ID' ) );

	if ( array_diff( $student_ids, $enrolled ) )
	{
		NextApiSend( 400, [ 'error' => 'student_not_found', 'studentIds' => array_values( array_diff( $student_ids, $enrolled ) ) ] );
	}

	db_trans_start();

	DBQuery( "DELETE FROM next_grad_students
		WHERE SCHOOL_ID='" . UserSchool() . "'
		AND STUDENT_ID IN (" . implode( ',', $student_ids ) . ")" );

	if ( $plan_id )
	{
		DBQuery( "INSERT INTO next_grad_students (SCHOOL_ID,STUDENT_ID,PLAN_ID,ASSIGNED_BY)
			SELECT '" . UserSchool() . "',STUDENT_ID,'" . $plan_id . "','" . (int) User( 'STAFF_ID' ) . "'
			FROM unnest(ARRAY[" . implode( ',', $student_ids ) . "]) AS STUDENT_ID" );
	}

	db_trans_commit();

	return [ 'assigned' => count( $student_ids ), 'planId' => $plan_id ?: null ];
}

/**
 * A student's audit, against their plan or, to compare, another one
 *
 * @param int $student_id Student ID.
 * @param int $plan_id    Plan ID, 0 for the student's own.
 *
 * @return array
 */
function NextGradAudit( $student_id, $plan_id )
{
	NextGradAllowed();

	if ( ! DBGetOne( "SELECT 1 FROM student_enrollment
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'" ) )
	{
		NextApiSend( 404, [ 'error' => 'student_not_found' ] );
	}

	$grade_id = (int) DBGetOne( "SELECT GRADE_ID FROM student_enrollment
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY START_DATE DESC
		LIMIT 1" );

	$assigned_id = (int) DBGetOne( "SELECT PLAN_ID FROM next_grad_students
		WHERE STUDENT_ID='" . (int) $student_id . "'
		AND SCHOOL_ID='" . UserSchool() . "'" );

	$plans = _nextGradPlans();

	$plan = null;

	if ( $plan_id )
	{
		if ( ! isset( $plans[ $plan_id ] ) )
		{
			NextApiSend( 404, [ 'error' => 'plan_not_found' ] );
		}

		$plan = $plans[ $plan_id ];
	}
	elseif ( $assigned_id && isset( $plans[ $assigned_id ] ) )
	{
		$plan = $plans[ $assigned_id ];
	}

	$data = _nextGradLoad( [ $student_id ] );

	$courses = _nextGradInstances(
		issetVal( $data['lines'][ $student_id ], [] ),
		issetVal( $data['schedule'][ $student_id ], [] ),
		issetVal( $data['requests'][ $student_id ], [] )
	);

	$can = _nextGradCan();

	return [
		'studentId' => (int) $student_id,
		'assignedPlanId' => $assigned_id ?: null,
		'plan' => $plan ? [
			'id' => $plan['id'],
			'title' => $plan['title'],
			'description' => $plan['description'],
			'totalCredits' => $plan['totalCredits'],
		] : null,
		'whatIf' => $plan && $plan['id'] !== $assigned_id,
		'plans' => array_values( array_map( function( $plan )
		{
			return [ 'id' => $plan['id'], 'title' => $plan['title'], 'totalCredits' => $plan['totalCredits'] ];
		}, $plans ) ),
		'groups' => _nextGradGroups(),
		'tags' => _nextGradTags(),
		'courses' => $courses,
		'audit' => $plan ? _nextGradAllocate( $plan, $courses, $grade_id ?: null ) : null,
		'today' => DBDate(),
		'canAssign' => $can['assign'],
		'canSetup' => $can['setup'],
	];
}

/**
 * Credit summary of many students (student list)
 *
 * @param array $assigned [ student ID => plan ID or 0 ]
 * @param array $plans    _nextGradPlans()
 * @param array $grades   [ student ID => grade level ID ]
 * @param array $data     _nextGradLoad() of these students, when already loaded.
 *
 * @return array [ student ID => { earned, inProgress, required, status, short, pace } ]
 */
function _nextGradSummaries( $assigned, $plans, $grades = [], $data = null )
{
	$summaries = [];

	if ( $data === null )
	{
		$data = _nextGradLoad( array_keys( $assigned ) );
	}

	foreach ( $assigned as $student_id => $plan_id )
	{
		$courses = _nextGradInstances(
			issetVal( $data['lines'][ $student_id ], [] ),
			issetVal( $data['schedule'][ $student_id ], [] ),
			issetVal( $data['requests'][ $student_id ], [] )
		);

		if ( $plan_id && isset( $plans[ $plan_id ] ) )
		{
			$audit = _nextGradAllocate( $plans[ $plan_id ], $courses, issetVal( $grades[ $student_id ] ) );

			$summaries[ $student_id ] = [
				'earned' => $audit['earned'],
				'inProgress' => $audit['inProgress'],
				'required' => $audit['required'],
				'status' => $audit['status'],
				'short' => $audit['short'],
				'pace' => $audit['pace'],
			];

			continue;
		}

		$earned = 0;

		$in_progress = 0;

		foreach ( $courses as $course )
		{
			$earned += $course['countedEarned'];

			$in_progress += $course['countedInProgress'];
		}

		$summaries[ $student_id ] = [
			'earned' => round( $earned, 2 ),
			'inProgress' => round( $in_progress, 2 ),
			'required' => null,
			'status' => 'no_plan',
			'short' => [],
			'pace' => null,
		];
	}

	return $summaries;
}

/**
 * Posted grades (all years, all schools) and this year's classes of students
 *
 * @param int[] $student_ids Student IDs.
 *
 * @return array { lines: [ student ID => rows ], schedule: [ student ID => rows ], requests: [ student ID => rows ] }
 */
function _nextGradLoad( $student_ids )
{
	$data = [ 'lines' => [], 'schedule' => [], 'requests' => [] ];

	$student_ids = array_filter( array_map( 'intval', $student_ids ) );

	if ( ! $student_ids )
	{
		return $data;
	}

	foreach ( array_chunk( $student_ids, 500 ) as $chunk )
	{
		$in = implode( ',', $chunk );

		$lines_RET = DBGet( "SELECT g.ID,g.STUDENT_ID,g.SYEAR,g.SCHOOL_ID,g.MARKING_PERIOD_ID,g.COURSE_PERIOD_ID,
			g.COURSE_TITLE,g.GRADE_LETTER,g.GRADE_PERCENT,g.CREDIT_ATTEMPTED,g.CREDIT_EARNED,g.CREDIT_CATEGORY,
			g.WEIGHTED_GP,g.UNWEIGHTED_GP,g.GP_SCALE,g.CLASS_RANK,
			mp.MP_TYPE,mp.PARENT_ID,mp.TITLE AS MP_TITLE,mp.SHORT_NAME AS MP_SHORT,mp.SORT_ORDER AS MP_SORT,
			cp.COURSE_ID
			FROM student_report_card_grades g
			LEFT JOIN marking_periods mp ON mp.MARKING_PERIOD_ID=g.MARKING_PERIOD_ID
			LEFT JOIN course_periods cp ON cp.COURSE_PERIOD_ID=g.COURSE_PERIOD_ID
			WHERE g.STUDENT_ID IN (" . $in . ")
			ORDER BY g.SYEAR,mp.SORT_ORDER IS NULL,mp.SORT_ORDER,g.ID" );

		foreach ( (array) $lines_RET as $row )
		{
			$data['lines'][ (int) $row['STUDENT_ID'] ][] = $row;
		}

		$schedule_RET = DBGet( "SELECT DISTINCT s.STUDENT_ID,s.COURSE_PERIOD_ID,cp.COURSE_ID,cp.CREDITS,
			c.TITLE AS COURSE_TITLE,mp.TITLE AS MP_TITLE,mp.SHORT_NAME AS MP_SHORT
			FROM schedule s
			JOIN course_periods cp ON cp.COURSE_PERIOD_ID=s.COURSE_PERIOD_ID
			JOIN courses c ON c.COURSE_ID=cp.COURSE_ID
			LEFT JOIN marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
			WHERE s.STUDENT_ID IN (" . $in . ")
			AND s.SYEAR='" . UserSyear() . "'
			AND s.SCHOOL_ID='" . UserSchool() . "'
			AND (s.END_DATE IS NULL OR s.END_DATE>='" . DBDate() . "')" );

		foreach ( (array) $schedule_RET as $row )
		{
			$data['schedule'][ (int) $row['STUDENT_ID'] ][ (int) $row['COURSE_PERIOD_ID'] ] = $row;
		}

		// Requested courses, this year and later; credits: the course's credit hours,
		// else its sections' credits.
		$requests_RET = DBGet( "SELECT DISTINCT ON (r.STUDENT_ID,r.SYEAR,r.COURSE_ID)
			r.STUDENT_ID,r.SYEAR,r.COURSE_ID,c.TITLE AS COURSE_TITLE,
			COALESCE(c.CREDIT_HOURS,(SELECT MAX(cp.CREDITS) FROM course_periods cp WHERE cp.COURSE_ID=c.COURSE_ID)) AS CREDITS
			FROM schedule_requests r
			JOIN courses c ON c.COURSE_ID=r.COURSE_ID
			WHERE r.STUDENT_ID IN (" . $in . ")
			AND r.SYEAR>='" . UserSyear() . "'
			AND r.SCHOOL_ID='" . UserSchool() . "'
			ORDER BY r.STUDENT_ID,r.SYEAR,r.COURSE_ID" );

		foreach ( (array) $requests_RET as $row )
		{
			$data['requests'][ (int) $row['STUDENT_ID'] ][] = $row;
		}
	}

	return $data;
}

/**
 * Group of a Credit Category (code or title, case ignored)
 *
 * @param string $category Credit Category.
 *
 * @return int|null
 */
function _nextGradCategoryGroup( $category )
{
	static $by_name = null;

	if ( $by_name === null )
	{
		$by_name = [];

		foreach ( _nextGradGroups() as $group )
		{
			$by_name[ mb_strtolower( $group['title'] ) ] = $group['id'];

			if ( $group['code'] !== '' )
			{
				$by_name[ mb_strtolower( $group['code'] ) ] = $group['id'];
			}
		}
	}

	$category = mb_strtolower( trim( (string) $category ) );

	return $category !== '' && isset( $by_name[ $category ] ) ? $by_name[ $category ] : null;
}

/**
 * A student's courses: each section (or older course) once, with its credits
 *
 * @param array $lines    Posted grades (_nextGradLoad()).
 * @param array $schedule This year's classes (_nextGradLoad()).
 * @param array $requests Requested courses (_nextGradLoad()).
 *
 * @return array [ { key, courseTitle, syear, otherSchool, term, letter, earned, attempted, inProgress,
 *                   groupId, tagIds, source, state, countedEarned, countedInProgress } ]
 */
function _nextGradInstances( $lines, $schedule, $requests = [] )
{
	$instances = [];

	foreach ( $lines as $line )
	{
		// Progress periods never earn credit.
		if ( ! in_array( $line['MP_TYPE'], [ 'year', 'semester', 'quarter' ], true ) )
		{
			continue;
		}

		$key = $line['COURSE_PERIOD_ID'] ?
			'cp' . (int) $line['COURSE_PERIOD_ID'] :
			'h' . (int) $line['SYEAR'] . '-' . (int) $line['SCHOOL_ID'] . '-' . mb_strtolower( trim( (string) $line['COURSE_TITLE'] ) );

		if ( ! isset( $instances[ $key ] ) )
		{
			$instances[ $key ] = [
				'key' => $key,
				'courseTitle' => (string) $line['COURSE_TITLE'],
				'syear' => (int) $line['SYEAR'],
				'schoolId' => (int) $line['SCHOOL_ID'],
				'courseId' => $line['COURSE_ID'] ? (int) $line['COURSE_ID'] : 0,
				'category' => (string) $line['CREDIT_CATEGORY'],
				'lines' => [],
				'current' => null,
			];
		}

		$instances[ $key ]['lines'][] = $line;
	}

	foreach ( $schedule as $course_period_id => $class )
	{
		$key = 'cp' . (int) $course_period_id;

		if ( ! isset( $instances[ $key ] ) )
		{
			$instances[ $key ] = [
				'key' => $key,
				'courseTitle' => ParseMLField( $class['COURSE_TITLE'] ),
				'syear' => (int) UserSyear(),
				'schoolId' => (int) UserSchool(),
				'courseId' => (int) $class['COURSE_ID'],
				'category' => '',
				'lines' => [],
				'current' => null,
			];
		}

		$instances[ $key ]['current'] = $class;
	}

	// Requested courses not scheduled yet: in progress, for the course's credits.
	$scheduled = [];

	foreach ( $schedule as $class )
	{
		$scheduled[ (int) UserSyear() . '-' . (int) $class['COURSE_ID'] ] = true;
	}

	foreach ( $requests as $request )
	{
		$key = 'r' . (int) $request['SYEAR'] . '-' . (int) $request['COURSE_ID'];

		if ( isset( $scheduled[ (int) $request['SYEAR'] . '-' . (int) $request['COURSE_ID'] ] )
			|| (float) $request['CREDITS'] <= 0 )
		{
			continue;
		}

		$instances[ $key ] = [
			'key' => $key,
			'courseTitle' => ParseMLField( $request['COURSE_TITLE'] ),
			'syear' => (int) $request['SYEAR'],
			'schoolId' => (int) UserSchool(),
			'courseId' => (int) $request['COURSE_ID'],
			'category' => '',
			'lines' => [],
			'current' => null,
			'request' => $request,
		];
	}

	$courses = [];

	foreach ( $instances as $instance )
	{
		$counted = _nextGradCountedLines( $instance['lines'] );

		$earned = 0;

		$attempted = 0;

		foreach ( $counted as $line )
		{
			$earned += (float) $line['CREDIT_EARNED'];

			$attempted += (float) $line['CREDIT_ATTEMPTED'];
		}

		$in_progress = $instance['current'] ? max( 0, (float) $instance['current']['CREDITS'] - $attempted ) :
			( ! empty( $instance['request'] ) ? (float) $instance['request']['CREDITS'] : 0 );

		if ( $attempted <= 0 && $in_progress <= 0 )
		{
			// No credit at stake (Lunch, Advisory): leave it out.
			continue;
		}

		$settings = $instance['courseId'] ? _nextGradCourseSettings( $instance['courseId'] ) : null;

		$identities = [ 't' . mb_strtolower( trim( $instance['courseTitle'] ) ) ];

		if ( $settings )
		{
			$source = $settings['mapped'] ? 'course' : 'none';

			$identities[] = 'c' . _nextGradCourseRoot( $instance['courseId'] );
		}
		else
		{
			// Transfer and older grades: the school's course of the same title, else the Credit Category.
			$index = _nextGradCourseIndex();

			$title = mb_strtolower( trim( $instance['courseTitle'] ) );

			$settings = isset( $index['title'][ $title ] ) ? _nextGradCourseSettings( $index['title'][ $title ] ) : null;

			if ( $settings && $settings['mapped'] )
			{
				$source = 'title';

				$identities[] = 'c' . _nextGradCourseRoot( $index['title'][ $title ] );
			}
			else
			{
				$group_id = _nextGradCategoryGroup( $instance['category'] );

				$settings = [ 'groupId' => $group_id, 'tagIds' => [], 'repeatable' => false ];

				$source = $group_id ? 'category' : 'none';
			}
		}

		$last = $counted ? end( $counted ) : null;

		$courses[] = [
			'key' => $instance['key'],
			'courseTitle' => $instance['courseTitle'],
			'syear' => $instance['syear'],
			'otherSchool' => $instance['schoolId'] !== (int) UserSchool(),
			'term' => $counted ?
				( count( $counted ) > 1 ?
					implode( ', ', array_map( function( $line ) { return $line['MP_SHORT'] ?: $line['MP_TITLE']; }, $counted ) ) :
					( $last['MP_TITLE'] ?: $last['MP_SHORT'] ) ) :
				( ! empty( $instance['request'] ) ? 'Requested' :
					(string) ( $instance['current']['MP_TITLE'] ?: $instance['current']['MP_SHORT'] ) ),
			'letter' => $last ? (string) $last['GRADE_LETTER'] : null,
			'earned' => round( $earned, 2 ),
			'attempted' => round( $attempted, 2 ),
			'inProgress' => round( $in_progress, 2 ),
			'current' => (bool) $instance['current'],
			'requested' => ! empty( $instance['request'] ),
			'groupId' => $settings['groupId'],
			'tagIds' => $settings['tagIds'],
			'repeatable' => $settings['repeatable'],
			'source' => $source,
			'identities' => $identities,
		];
	}

	// The same course: same course in another year (rollover chain), or same title.
	$owner = [];

	foreach ( $courses as $index => $course )
	{
		$id = null;

		foreach ( $course['identities'] as $key )
		{
			if ( isset( $owner[ $key ] ) )
			{
				$id = $owner[ $key ];

				break;
			}
		}

		$id = $id === null ? $index : $id;

		foreach ( $course['identities'] as $key )
		{
			$owner[ $key ] = $id;
		}

		$courses[ $index ]['identity'] = $id;
	}

	// Retakes of a course that is not repeatable: the attempt with the most credits
	// counts; on a tie, the one with more credits earned, then the latest.
	$best = [];

	foreach ( $courses as $index => $course )
	{
		if ( $course['repeatable'] )
		{
			continue;
		}

		$rank = [ $course['earned'] + $course['inProgress'], $course['earned'], $course['syear'] ];

		$id = $course['identity'];

		if ( $rank[0] > 0
			&& ( ! isset( $best[ $id ] ) || $rank > $best[ $id ]['rank'] ) )
		{
			$best[ $id ] = [ 'index' => $index, 'rank' => $rank ];
		}
	}

	foreach ( $courses as $index => &$course )
	{
		$repeat = ! $course['repeatable']
			&& isset( $best[ $course['identity'] ] )
			&& $best[ $course['identity'] ]['index'] !== $index
			&& $course['earned'] + $course['inProgress'] > 0;

		$course['state'] = $repeat ? 'repeat' :
			( $course['inProgress'] > 0 ? 'in_progress' :
				( $course['earned'] > 0 ? 'earned' : 'failed' ) );

		$course['countedEarned'] = $repeat ? 0 : $course['earned'];

		$course['countedInProgress'] = $repeat ? 0 : $course['inProgress'];

		unset( $course['identity'], $course['identities'] );
	}

	unset( $course );

	usort( $courses, function( $a, $b )
	{
		return [ $a['syear'], $a['courseTitle'] ] <=> [ $b['syear'], $b['courseTitle'] ];
	} );

	return $courses;
}

/**
 * The grades of one section that count: the year grade, else each semester's
 * grade, else that semester's quarter grades (and quarters with no semester)
 *
 * @param array $lines Posted grades of one section, in marking period order.
 *
 * @return array
 */
function _nextGradCountedLines( $lines )
{
	$by_type = [ 'year' => [], 'semester' => [], 'quarter' => [] ];

	foreach ( $lines as $line )
	{
		$by_type[ $line['MP_TYPE'] ][] = $line;
	}

	if ( $by_type['year'] )
	{
		return $by_type['year'];
	}

	$semesters = array_flip( array_map( 'intval', array_column( $by_type['semester'], 'MARKING_PERIOD_ID' ) ) );

	$counted = $by_type['semester'];

	foreach ( $by_type['quarter'] as $line )
	{
		if ( ! isset( $semesters[ (int) $line['PARENT_ID'] ] ) )
		{
			$counted[] = $line;
		}
	}

	return $counted;
}

/**
 * Fill a plan's requirements with a student's credits
 *
 * @param array $plan    Plan (_nextGradPlans()).
 * @param array    $courses  _nextGradInstances()
 * @param int|null $grade_id Student's grade level (_nextGradPace()).
 *
 * @return array { required, earned, inProgress, needed, status, short, pace, requirements, extra }
 *               short: requirements not covered even if every current class is passed.
 *               Before the plan's final year, such requirements are "not_yet", not "short".
 */
function _nextGradAllocate( $plan, $courses, $grade_id = null )
{
	$epsilon = 0.0001;

	$electives_index = null;

	foreach ( $plan['requirements'] as $index => $requirement )
	{
		if ( $requirement['kind'] === 'electives' )
		{
			$electives_index = $index;
		}
	}

	// Credits still free of each course: earned, in progress.
	$free = [];

	foreach ( $courses as $i => $course )
	{
		if ( $course['countedEarned'] > 0 || $course['countedInProgress'] > 0 )
		{
			$free[ $i ] = [ 'i' => $i, 'e' => $course['countedEarned'], 'p' => $course['countedInProgress'] ];
		}
	}

	/**
	 * Fill $credits from pieces: earned credits first, then in progress
	 *
	 * @return array { earned, inProgress, items: [ i => { e, p } ], left: pieces }
	 */
	$fill = function( $pieces, $credits ) use ( $epsilon )
	{
		$result = [ 'earned' => 0, 'inProgress' => 0, 'items' => [], 'left' => [] ];

		foreach ( [ 'e', 'p' ] as $kind )
		{
			foreach ( $pieces as $p => $piece )
			{
				$room = $credits - $result['earned'] - $result['inProgress'];

				$take = max( 0, min( $piece[ $kind ], $room ) );

				if ( $take > $epsilon )
				{
					$result[ $kind === 'e' ? 'earned' : 'inProgress' ] += $take;

					$item = &$result['items'][ $piece['i'] ];

					$item[ $kind ] = issetVal( $item[ $kind ], 0 ) + $take;

					unset( $item );
				}

				$pieces[ $p ][ $kind ] -= $take;
			}
		}

		foreach ( $pieces as $piece )
		{
			if ( $piece['e'] > $epsilon || $piece['p'] > $epsilon )
			{
				$result['left'][] = $piece;
			}
		}

		return $result;
	};

	$status = function( $credits, $earned, $in_progress ) use ( $epsilon )
	{
		return $earned + $epsilon >= $credits ? 'met' :
			( $earned + $in_progress + $epsilon >= $credits ? 'in_progress' : 'short' );
	};

	$items = function( $items ) use ( $courses )
	{
		$list = [];

		foreach ( $items as $i => $item )
		{
			$list[] = [
				'key' => $courses[ $i ]['key'],
				'earned' => round( issetVal( $item['e'], 0 ), 2 ),
				'inProgress' => round( issetVal( $item['p'], 0 ), 2 ),
			];
		}

		return $list;
	};

	/**
	 * Subrequirements of a requirement: credits of the requirement's courses
	 * (Electives: the credits that came to it) with one of their tags, each
	 * credit serving one subrequirement
	 */
	$subs = function( $requirement, $pieces ) use ( $courses, $fill, $status, $items )
	{
		$results = [];

		$used = [];

		foreach ( $requirement['subs'] as $sub )
		{
			$candidates = [];

			foreach ( $pieces as $piece )
			{
				$i = $piece['i'];

				if ( ! array_intersect( $courses[ $i ]['tagIds'], $sub['tagIds'] ) )
				{
					continue;
				}

				$candidates[] = [
					'i' => $i,
					'e' => max( 0, $piece['e'] - issetVal( $used[ $i ]['e'], 0 ) ),
					'p' => max( 0, $piece['p'] - issetVal( $used[ $i ]['p'], 0 ) ),
				];
			}

			$result = $fill( $candidates, $sub['credits'] );

			foreach ( $result['items'] as $i => $item )
			{
				$used[ $i ]['e'] = issetVal( $used[ $i ]['e'], 0 ) + issetVal( $item['e'], 0 );

				$used[ $i ]['p'] = issetVal( $used[ $i ]['p'], 0 ) + issetVal( $item['p'], 0 );
			}

			$results[] = [
				'id' => $sub['id'],
				'title' => $sub['title'],
				'credits' => (float) $sub['credits'],
				'tagIds' => $sub['tagIds'],
				'earned' => round( $result['earned'], 2 ),
				'inProgress' => round( $result['inProgress'], 2 ),
				'needed' => round( max( 0, $sub['credits'] - $result['earned'] - $result['inProgress'] ), 2 ),
				'status' => $status( $sub['credits'], $result['earned'], $result['inProgress'] ),
				'items' => $items( $result['items'] ),
			];
		}

		return $results;
	};

	// Which free credits each requirement can take: courses of its groups, or with one of its tags.
	$eligible = [];

	foreach ( $plan['requirements'] as $index => $requirement )
	{
		if ( $index === $electives_index )
		{
			continue;
		}

		$group_ids = issetVal( $requirement['groupIds'], [] );

		$tag_ids = issetVal( $requirement['tagIds'], [] );

		$eligible[ $index ] = [];

		foreach ( $free as $i => $piece )
		{
			$course = $courses[ $i ];

			if ( $requirement['kind'] === 'tags' ?
				array_intersect( $course['tagIds'], $tag_ids ) :
				$course['groupId'] && in_array( $course['groupId'], $group_ids ) )
			{
				$eligible[ $index ][] = $i;
			}
		}
	}

	$flow = _nextGradFlow( $free, $eligible, $plan['requirements'], $electives_index );

	// Credits no requirement or Electives took.
	$left = [];

	foreach ( $free as $i => $piece )
	{
		$left[ $i ] = [
			'i' => $i,
			'e' => max( 0, $piece['e'] - $flow['used'][ $i ]['e'] ),
			'p' => max( 0, $piece['p'] - $flow['used'][ $i ]['p'] ),
		];
	}

	$result_of = function( $index ) use ( $flow )
	{
		$result = [ 'earned' => 0, 'inProgress' => 0, 'items' => [] ];

		foreach ( isset( $flow['items'][ $index ] ) ? $flow['items'][ $index ] : [] as $i => $item )
		{
			$result['earned'] += $item['e'];

			$result['inProgress'] += $item['p'];

			$result['items'][ $i ] = $item;
		}

		return $result;
	};

	// Beyond its requirements: what Electives took and what nothing took.
	$overflow = [];

	foreach ( $free as $i => $piece )
	{
		// isset(), not issetVal(): that one takes a reference and would add the missing entry.
		$to_electives = isset( $flow['items'][ $electives_index ][ $i ] ) ? $flow['items'][ $electives_index ][ $i ] : [ 'e' => 0, 'p' => 0 ];

		$piece = [ 'i' => $i, 'e' => $left[ $i ]['e'] + $to_electives['e'], 'p' => $left[ $i ]['p'] + $to_electives['p'] ];

		if ( $piece['e'] > $epsilon || $piece['p'] > $epsilon )
		{
			$overflow[ $i ] = $piece;
		}
	}

	$results = [];

	foreach ( $plan['requirements'] as $index => $requirement )
	{
		if ( $index === $electives_index )
		{
			$results[ $index ] = [ 'result' => $result_of( $index ), 'subs' => $subs( $requirement, array_values( $overflow ) ) ];

			continue;
		}

		$result = $result_of( $index );

		// Subrequirements: the requirement's credits, and those of its courses beyond it.
		$pieces = [];

		foreach ( $eligible[ $index ] as $i )
		{
			$own = isset( $result['items'][ $i ] ) ? $result['items'][ $i ] : [ 'e' => 0, 'p' => 0 ];

			$more = isset( $overflow[ $i ] ) ? $overflow[ $i ] : [ 'e' => 0, 'p' => 0 ];

			if ( $own['e'] + $more['e'] > $epsilon || $own['p'] + $more['p'] > $epsilon )
			{
				$pieces[] = [ 'i' => $i, 'e' => $own['e'] + $more['e'], 'p' => $own['p'] + $more['p'] ];
			}
		}

		$results[ $index ] = [ 'result' => $result, 'subs' => $subs( $requirement, $pieces ) ];
	}

	$extra = array_values( array_filter( $left, function( $piece ) use ( $epsilon )
	{
		return $piece['e'] > $epsilon || $piece['p'] > $epsilon;
	} ) );

	$requirements = [];

	$short = [];

	$all_met = true;

	$all_on_track = true;

	foreach ( $plan['requirements'] as $index => $requirement )
	{
		$result = $results[ $index ]['result'];

		$state = $status( $requirement['credits'], $result['earned'], $result['inProgress'] );

		$sub_results = $results[ $index ]['subs'];

		foreach ( array_merge( [ [ 'status' => $state, 'title' => $requirement['title'] ] ], $sub_results ) as $part )
		{
			$all_met = $all_met && $part['status'] === 'met';

			$all_on_track = $all_on_track && $part['status'] !== 'short';

			if ( $part['status'] === 'short' )
			{
				$short[] = $part['title'];
			}
		}

		$requirements[] = [
			'id' => $requirement['id'],
			'title' => $requirement['title'],
			'kind' => $requirement['kind'],
			'credits' => (float) $requirement['credits'],
			'groupIds' => issetVal( $requirement['groupIds'], [] ),
			'tagIds' => issetVal( $requirement['tagIds'], [] ),
			'earned' => round( $result['earned'], 2 ),
			'inProgress' => round( $result['inProgress'], 2 ),
			'needed' => round( max( 0, $requirement['credits'] - $result['earned'] - $result['inProgress'] ), 2 ),
			'status' => $state,
			'items' => $items( $result['items'] ),
			'subs' => $sub_results,
		];
	}

	$earned = 0;

	$in_progress = 0;

	foreach ( $courses as $course )
	{
		$earned += $course['countedEarned'];

		$in_progress += $course['countedInProgress'];
	}

	$total = (float) $plan['totalCredits'];

	$total_state = $status( $total, $earned, $in_progress );

	if ( $total_state === 'short' )
	{
		$short[] = 'Total credits';
	}

	$pace = _nextGradPace( $plan, $grade_id );

	if ( $all_met && $total_state === 'met' )
	{
		$overall = 'complete';
	}
	elseif ( $pace['final'] )
	{
		$overall = $all_on_track && $total_state !== 'short' ? 'on_track' : 'behind';
	}
	else
	{
		// Before the final year: credits so far against the pace.
		$overall = $earned + $in_progress + $epsilon >= $pace['expected'] ? 'on_track' : 'behind';

		// Not taken yet is no shortfall before the final year.
		$not_yet = function( $part )
		{
			if ( $part['status'] === 'short' )
			{
				$part['status'] = 'not_yet';
			}

			return $part;
		};

		foreach ( $requirements as &$requirement )
		{
			$requirement = $not_yet( $requirement );

			$requirement['subs'] = array_map( $not_yet, $requirement['subs'] );
		}

		unset( $requirement );
	}

	$extra_items = [];

	foreach ( $extra as $piece )
	{
		$extra_items[ $piece['i'] ] = [ 'e' => $piece['e'], 'p' => $piece['p'] ];
	}

	return [
		'required' => $total,
		'earned' => round( $earned, 2 ),
		'inProgress' => round( $in_progress, 2 ),
		'needed' => round( max( 0, $total - $earned - $in_progress ), 2 ),
		'status' => $overall,
		'short' => $short,
		'pace' => $pace,
		'requirements' => $requirements,
		'extra' => $items( $extra_items ),
	];
}

/**
 * Spread a student's credits over a plan's requirements so they cover as much as
 * possible (maximum flow): a course taken later can take a requirement's place
 * so that an earlier course fills another one it alone can fill
 *
 * In four rounds, each keeping what the ones before covered: earned credits into
 * the requirements, then credits in progress, then earned credits into Electives,
 * then credits in progress. Among equal answers, plan order and course order win.
 *
 * @param array    $free            [ course index => { i, e, p } ] credits to give.
 * @param array    $eligible        [ requirement index => course indexes ] (Electives left out).
 * @param array    $requirements    Plan's requirements.
 * @param int|null $electives_index Index of the Electives requirement.
 *
 * @return array { items: [ requirement index => [ course index => { e, p } ] ], used: [ course index => { e, p } ] }
 */
function _nextGradFlow( $free, $eligible, $requirements, $electives_index )
{
	$epsilon = 0.000001;

	$to = [];

	$cap = [];

	$adj = [];

	$add = function( $u, $v, $c ) use ( &$to, &$cap, &$adj )
	{
		$e = count( $to );

		$to[ $e ] = $v;
		$cap[ $e ] = (float) $c;
		$adj[ $u ][] = $e;

		$to[ $e + 1 ] = $u;
		$cap[ $e + 1 ] = 0.0;
		$adj[ $v ][] = $e + 1;

		return $e;
	};

	// Edmonds-Karp: shortest augmenting paths, nodes visited in the order edges were added.
	$augment = function() use ( &$to, &$cap, &$adj, $epsilon )
	{
		while ( true )
		{
			$parent = [ 'S' => -1 ];

			$queue = [ 'S' ];

			for ( $q = 0; $q < count( $queue ) && ! isset( $parent['T'] ); $q++ )
			{
				foreach ( issetVal( $adj[ $queue[ $q ] ], [] ) as $e )
				{
					if ( $cap[ $e ] > $epsilon && ! isset( $parent[ $to[ $e ] ] ) )
					{
						$parent[ $to[ $e ] ] = $e;

						$queue[] = $to[ $e ];
					}
				}
			}

			if ( ! isset( $parent['T'] ) )
			{
				return;
			}

			$amount = INF;

			for ( $v = 'T'; $v !== 'S'; $v = $to[ $parent[ $v ] ^ 1 ] )
			{
				$amount = min( $amount, $cap[ $parent[ $v ] ] );
			}

			for ( $v = 'T'; $v !== 'S'; $v = $to[ $parent[ $v ] ^ 1 ] )
			{
				$cap[ $parent[ $v ] ] -= $amount;

				$cap[ $parent[ $v ] ^ 1 ] += $amount;
			}
		}
	};

	$big = 1000000.0;

	// Links course => requirement: [ edge, requirement index, course index, e or p ].
	$links = [];

	foreach ( $requirements as $index => $requirement )
	{
		if ( $index !== $electives_index )
		{
			$add( 'R' . $index, 'T', $requirement['credits'] );
		}
	}

	foreach ( [ 'e', 'p' ] as $kind )
	{
		foreach ( $free as $i => $piece )
		{
			if ( $piece[ $kind ] <= $epsilon )
			{
				continue;
			}

			$add( 'S', $kind . $i, $piece[ $kind ] );

			foreach ( $requirements as $index => $requirement )
			{
				if ( $index !== $electives_index
					&& in_array( $i, $eligible[ $index ], true ) )
				{
					$links[] = [ $add( $kind . $i, 'R' . $index, $big ), $index, $i, $kind ];
				}
			}
		}

		$augment();
	}

	if ( $electives_index !== null )
	{
		$add( 'R' . $electives_index, 'T', $requirements[ $electives_index ]['credits'] );

		foreach ( [ 'e', 'p' ] as $kind )
		{
			foreach ( $free as $i => $piece )
			{
				if ( $piece[ $kind ] > $epsilon )
				{
					$links[] = [ $add( $kind . $i, 'R' . $electives_index, $big ), $electives_index, $i, $kind ];
				}
			}

			$augment();
		}
	}

	$items = [];

	$used = [];

	foreach ( $free as $i => $piece )
	{
		$used[ $i ] = [ 'e' => 0, 'p' => 0 ];
	}

	foreach ( $links as $link )
	{
		list( $e, $index, $i, $kind ) = $link;

		// Flow on the link: the capacity of its reverse edge.
		$amount = $cap[ $e ^ 1 ];

		if ( $amount <= $epsilon )
		{
			continue;
		}

		if ( ! isset( $items[ $index ][ $i ] ) )
		{
			$items[ $index ][ $i ] = [ 'e' => 0, 'p' => 0 ];
		}

		$items[ $index ][ $i ][ $kind ] += $amount;

		$used[ $i ][ $kind ] += $amount;
	}

	return [ 'items' => $items, 'used' => $used ];
}
