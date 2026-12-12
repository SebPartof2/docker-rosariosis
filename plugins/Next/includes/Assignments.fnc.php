<?php
/**
 * Assignments: read, add, edit and delete, as modules/Grades/Assignments.php does
 *
 * Same checks and side effects as the classic screen: the assignment must be the
 * teacher's, in the section's course and in the quarter; saving recalculates
 * final grades when "Automatically save final grades" is on; deleting removes
 * its grades, file and online submissions; Assignments.php hooks are called.
 * Not in Next: the assignment file upload (kept as is on edit) and the
 * description editor (plain text here; an existing rich description is only
 * replaced when the teacher edits it).
 *
 * Requires Gradebook.fnc.php and Section.fnc.php.
 *
 * @package Next plugin
 */

require_once 'modules/Grades/includes/StudentAssignments.fnc.php';
require_once 'ProgramFunctions/FileUpload.fnc.php';

/**
 * One assignment, for the edit form
 *
 * @param int $course_period_id Course period ID.
 * @param int $mp_id            Quarter ID, 0 for the current one.
 * @param int $assignment_id    Assignment ID.
 *
 * @return array
 */
function NextAssignment( $course_period_id, $mp_id, $assignment_id )
{
	$section = _nextAssignmentsSection( $course_period_id );

	$mp_id = NextGradebookMP( $mp_id );

	$assignment = _nextAssignmentOwned( $section, $mp_id, $assignment_id );

	return [
		'assignment' => [
			'id' => (int) $assignment['ASSIGNMENT_ID'],
			'typeId' => (int) $assignment['ASSIGNMENT_TYPE_ID'],
			'title' => $assignment['TITLE'],
			'points' => (int) $assignment['POINTS'],
			'defaultPoints' => $assignment['DEFAULT_POINTS'] === null ? '' :
				( (int) $assignment['DEFAULT_POINTS'] === -1 ? '*' : (string) (int) $assignment['DEFAULT_POINTS'] ),
			'weight' => $assignment['WEIGHT'] === null ? null : (int) $assignment['WEIGHT'],
			'description' => _nextHtmlToText( (string) $assignment['DESCRIPTION'] ),
			'assignedDate' => $assignment['ASSIGNED_DATE'],
			'dueDate' => $assignment['DUE_DATE'],
			'allSections' => ! empty( $assignment['COURSE_ID'] ),
			'submission' => $assignment['SUBMISSION'] === 'Y',
			'hasFile' => (string) $assignment['FILE'] !== '',
			'grades' => (int) DBGetOne( "SELECT COUNT(1)
				FROM gradebook_grades
				WHERE ASSIGNMENT_ID='" . (int) $assignment['ASSIGNMENT_ID'] . "'" ),
		],
	];
}

/**
 * Add or edit an assignment
 *
 * Body: { coursePeriodId, markingPeriodId, id (0: new), typeId | newType { title, percent },
 * title, points, defaultPoints, weight, description?, assignedDate, dueDate,
 * allSections (new only), submission }
 *
 * @param array $body Request body.
 *
 * @return array { assignmentId, gradebook }
 */
function NextAssignmentSave( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextAssignmentsSection( $course_period_id );

	$mp_id = NextGradebookMP( (int) issetVal( $body['markingPeriodId'] ) );

	$assignment_id = (int) issetVal( $body['id'] );

	$current = $assignment_id ? _nextAssignmentOwned( $section, $mp_id, $assignment_id ) : null;

	$config = ProgramUserConfig( 'Gradebook' );

	$weight_assignments = ! empty( $config['WEIGHT_ASSIGNMENTS'] );

	$title = NextApiText( issetVal( $body['title'], '' ), 100 );

	if ( $title === '' )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'title' ] );
	}

	// Whole points, 0 for extra credit (not when weighting assignments).
	$points = _nextWholeNumber( issetVal( $body['points'], '' ) );

	if ( $points === null
		|| $points > 9999
		|| ( $weight_assignments && $points < 1 ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'points' ] );
	}

	$default_points = trim( (string) issetVal( $body['defaultPoints'], '' ) );

	if ( $default_points === '*' )
	{
		$default_points = '-1';
	}
	elseif ( $default_points !== '' )
	{
		$default_points = _nextWholeNumber( $default_points );

		if ( $default_points === null || $default_points > 9999 )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'defaultPoints' ] );
		}
	}

	$weight = '';

	if ( $weight_assignments )
	{
		$weight = _nextWholeNumber( issetVal( $body['weight'], '' ) );

		if ( $weight === null || $weight > 100 )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'weight' ] );
		}
	}

	$dates = [];

	foreach ( [ 'assignedDate' => 'ASSIGNED_DATE', 'dueDate' => 'DUE_DATE' ] as $key => $column )
	{
		$date = trim( (string) issetVal( $body[ $key ], '' ) );

		if ( $date !== '' && ! NextApiIsDate( $date ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => $key ] );
		}

		$dates[ $column ] = $date;
	}

	if ( $dates['ASSIGNED_DATE'] !== ''
		&& $dates['DUE_DATE'] !== ''
		&& $dates['DUE_DATE'] < $dates['ASSIGNED_DATE'] )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'dueDate', 'reason' => 'due_before_assigned' ] );
	}

	db_trans_start();

	$type_id = _nextAssignmentType( $section, $mp_id, $body );

	$columns = [
		'ASSIGNMENT_TYPE_ID' => $type_id,
		'TITLE' => $title,
		'POINTS' => $points,
		'DEFAULT_POINTS' => $default_points,
		'ASSIGNED_DATE' => $dates['ASSIGNED_DATE'],
		'DUE_DATE' => $dates['DUE_DATE'],
		'SUBMISSION' => ! empty( $body['submission'] ) ? 'Y' : '',
	];

	if ( $weight_assignments )
	{
		$columns['WEIGHT'] = $weight;
	}

	if ( array_key_exists( 'description', $body ) )
	{
		// Plain text from Next, stored as the HTML RosarioSIS shows (escaped once, for SQL).
		$description = trim( strip_tags( is_scalar( $body['description'] ) ? (string) $body['description'] : '' ) );

		$columns['DESCRIPTION'] = $description === '' ? '' :
			DBEscapeString( nl2br( htmlspecialchars( $description, ENT_QUOTES, 'UTF-8' ), false ) );
	}

	if ( $current )
	{
		DBUpdate( 'gradebook_assignments', $columns, [ 'ASSIGNMENT_ID' => $assignment_id ] );

		$recalculate = (int) $current['POINTS'] !== (int) $points
			|| (string) $current['WEIGHT'] !== (string) $weight
			|| (string) $current['ASSIGNED_DATE'] !== $dates['ASSIGNED_DATE']
			|| (string) $current['DUE_DATE'] !== $dates['DUE_DATE'];
	}
	else
	{
		$columns['STAFF_ID'] = User( 'STAFF_ID' );
		$columns['MARKING_PERIOD_ID'] = $mp_id;

		if ( ! empty( $body['allSections'] ) )
		{
			$columns['COURSE_ID'] = (int) $section['COURSE_ID'];
		}
		else
		{
			$columns['COURSE_PERIOD_ID'] = UserCoursePeriod();
		}

		DBInsert( 'gradebook_assignments', $columns );

		$assignment_id = (int) DBLastInsertID();

		$recalculate = true;
	}

	db_trans_commit();

	if ( $recalculate && ! empty( $config['AUTO_SAVE_FINAL_GRADES'] ) )
	{
		FinalGradesAllMPSave( UserCoursePeriod(), $mp_id );
	}

	// Hooks read the assignment ID from the request, as in Assignments.php.
	$_REQUEST['assignment_id'] = $assignment_id;

	do_action( $current ? 'Grades/Assignments.php|update_assignment' : 'Grades/Assignments.php|create_assignment' );

	return [
		'assignmentId' => $assignment_id,
		'gradebook' => NextGradebook( $course_period_id, $mp_id ),
	];
}

/**
 * Delete an assignment, its grades, file and online submissions
 *
 * Body: { coursePeriodId, markingPeriodId, id }
 *
 * @param array $body Request body.
 *
 * @return array Fresh gradebook payload.
 */
function NextAssignmentDelete( $body )
{
	$course_period_id = (int) issetVal( $body['coursePeriodId'] );

	$section = _nextAssignmentsSection( $course_period_id );

	$mp_id = NextGradebookMP( (int) issetVal( $body['markingPeriodId'] ) );

	$assignment = _nextAssignmentOwned( $section, $mp_id, (int) issetVal( $body['id'] ) );

	$assignment_id = (int) $assignment['ASSIGNMENT_ID'];

	$course_title = DBGetOne( "SELECT c.TITLE
		FROM gradebook_assignment_types gat,courses c
		WHERE c.COURSE_ID=gat.COURSE_ID
		AND gat.ASSIGNMENT_TYPE_ID='" . (int) $assignment['ASSIGNMENT_TYPE_ID'] . "'" );

	db_trans_start();

	foreach ( [ 'gradebook_grades', 'student_assignments', 'gradebook_assignments' ] as $table )
	{
		DBQuery( "DELETE FROM " . DBEscapeIdentifier( $table ) . "
			WHERE ASSIGNMENT_ID='" . $assignment_id . "'" );
	}

	db_trans_commit();

	// Files, once the rows are gone. FileDelete() only deletes inside upload folders.
	if ( (string) $assignment['FILE'] !== '' )
	{
		FileDelete( $assignment['FILE'] );
	}

	// Submission files: [course title]_[assignment ID]_* in the quarter's teacher folder
	// (GetAssignmentsFilesPath() uses UserMP(): build the path for this quarter).
	$submissions_path = GetAssignmentsFilesPath( 0 ) . UserSyear() . '/Quarter' . $mp_id .
		'/Teacher' . User( 'STAFF_ID' ) . '/';

	foreach ( glob( $submissions_path . no_accents( $course_title . '_' . $assignment_id . '_' ) . '*' ) ?: [] as $file )
	{
		FileDelete( $file );
	}

	$config = ProgramUserConfig( 'Gradebook' );

	if ( ! empty( $config['AUTO_SAVE_FINAL_GRADES'] ) )
	{
		FinalGradesAllMPSave( UserCoursePeriod(), $mp_id );
	}

	$_REQUEST['assignment_id'] = $assignment_id;

	do_action( 'Grades/Assignments.php|delete_assignment' );

	return NextGradebook( $course_period_id, $mp_id );
}

/**
 * Section whose assignments the teacher may manage
 *
 * @param int $course_period_id Course period ID.
 *
 * @return array Section row.
 */
function _nextAssignmentsSection( $course_period_id )
{
	$section = _nextGradebookSection( $course_period_id );

	if ( ! AllowUse( 'Grades/Assignments.php' ) )
	{
		NextApiSend( 403, [ 'error' => 'not_allowed' ] );
	}

	return $section;
}

/**
 * The teacher's assignment of the section in the quarter (Assignments.php check)
 *
 * @param array $section       Section row.
 * @param int   $mp_id         Quarter ID.
 * @param int   $assignment_id Assignment ID.
 *
 * @return array Assignment row.
 */
function _nextAssignmentOwned( $section, $mp_id, $assignment_id )
{
	$assignment = DBGet( "SELECT ASSIGNMENT_ID,ASSIGNMENT_TYPE_ID,TITLE,POINTS,DEFAULT_POINTS,WEIGHT,
		DESCRIPTION,ASSIGNED_DATE,DUE_DATE,COURSE_ID,SUBMISSION,FILE
		FROM gradebook_assignments
		WHERE ASSIGNMENT_ID='" . (int) $assignment_id . "'
		AND STAFF_ID='" . User( 'STAFF_ID' ) . "'
		AND (COURSE_ID='" . (int) $section['COURSE_ID'] . "' OR COURSE_PERIOD_ID='" . UserCoursePeriod() . "')
		AND MARKING_PERIOD_ID='" . (int) $mp_id . "'" );

	if ( ! $assignment )
	{
		NextApiSend( 404, [ 'error' => 'assignment_not_found' ] );
	}

	return $assignment[1];
}

/**
 * Category of the assignment: one of the section's, or a new one
 * (new: as Assignments.php adds an assignment type, for the course).
 *
 * @param array $section Section row.
 * @param int   $mp_id   Quarter ID.
 * @param array $body    Request body.
 *
 * @return int Assignment type ID.
 */
function _nextAssignmentType( $section, $mp_id, $body )
{
	if ( ! empty( $body['newType'] ) && is_array( $body['newType'] ) )
	{
		$title = NextApiText( issetVal( $body['newType']['title'], '' ), 100 );

		if ( $title === '' )
		{
			NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'newType' ] );
		}

		$columns = [
			'STAFF_ID' => User( 'STAFF_ID' ),
			'COURSE_ID' => (int) $section['COURSE_ID'],
			'CREATED_MP' => $mp_id,
			'TITLE' => $title,
		];

		$percent = trim( (string) issetVal( $body['newType']['percent'], '' ) );

		if ( $percent !== '' )
		{
			if ( ! is_numeric( $percent ) || $percent < 0 || $percent > 100 )
			{
				NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'newTypePercent' ] );
			}

			$columns['FINAL_GRADE_PERCENT'] = (string) ( $percent / 100 );
		}

		DBInsert( 'gradebook_assignment_types', $columns );

		return (int) DBLastInsertID();
	}

	$type_id = (int) issetVal( $body['typeId'] );

	$types = _nextGradebookTypes( $section, $mp_id );

	if ( empty( $types[ $type_id ] ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_field', 'field' => 'typeId' ] );
	}

	return $type_id;
}

/**
 * Whole number >= 0 from a request value
 *
 * @param mixed $value Value.
 *
 * @return int|null Null if not a whole number >= 0.
 */
function _nextWholeNumber( $value )
{
	$value = trim( is_scalar( $value ) ? (string) $value : '' );

	return preg_match( '/^\d{1,6}$/', $value ) ? (int) $value : null;
}

/**
 * Description HTML (TinyMCE) as plain text for the Next form
 *
 * @param string $html HTML.
 *
 * @return string
 */
function _nextHtmlToText( $html )
{
	// A line break tag is often followed by a newline already: count it once.
	$text = preg_replace( '#(<br\s*/?>|</p>|</div>|</li>)\r?\n?#i', "\n", $html );

	$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES, 'UTF-8' );

	return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
}
