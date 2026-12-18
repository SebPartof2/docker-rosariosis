<?php
/**
 * Teacher MCP: tools that cover many teachers or sections in one call
 *
 * - save_sections: attendance and grades of many sections (each with its
 *   teacher) in one call, in one database transaction by default;
 * - get_day_status: every section of the day, per teacher (attendance, grades);
 * - list_unread_all, mark_messages_read: messages of many teachers;
 * - list_intervention_updates: new intervention log notes and accommodations.
 *
 * RosarioSIS caches the user for the request: TeacherMcpSwitchTeacher() clears
 * those caches before acting as the next teacher. AllowUse() keeps its answers
 * in a static cache, so programs are checked again for each teacher here
 * (_teacherMcpTeacherCan()).
 *
 * @package Teacher MCP plugin
 */

/**
 * Tool definitions
 *
 * @return array
 */
function TeacherMcpBulkTools()
{
	$teacher_ids = [
		'type' => 'array',
		'items' => [ 'type' => 'integer' ],
		'description' => 'Only these teachers (IDs from list_teachers). Omit for every teacher of this connection.',
	];

	$date = [ 'type' => 'string', 'description' => 'Date, YYYY-MM-DD. Omit for today (the school\'s date).' ];

	$by_student = function( $type, $what )
	{
		return [
			'type' => 'object',
			'additionalProperties' => $type,
			'description' => $what . ', by student ID: {"10073": ...}.',
		];
	};

	$attendance = [
		'type' => 'object',
		'description' => 'Attendance for the date. Every student of the roster is saved: exceptions get their code, the others default_code_id ' .
			'(omitted: the code already entered, else the office\'s or the school\'s default code). Codes set by the office are kept.',
		'properties' => [
			'default_code_id' => [ 'type' => 'integer', 'description' => 'Code for everyone not in exceptions, e.g. Present. Code IDs from get_attendance.' ],
			'exceptions' => $by_student( [ 'type' => 'integer' ], 'Attendance code IDs' ),
			'comments' => $by_student( [ 'type' => 'string' ], 'Comments (up to 100 characters)' ),
			'period_id' => [ 'type' => 'integer', 'description' => 'Period, when the section meets in several periods that day.' ],
			'category_id' => [ 'type' => 'integer', 'description' => 'Attendance category (0 or omit: regular attendance).' ],
		],
		'additionalProperties' => false,
	];

	$grades = [
		'type' => 'array',
		'description' => 'Grades, one entry per assignment.',
		'items' => [
			'type' => 'object',
			'properties' => [
				'assignment_id' => [ 'type' => 'integer' ],
				'scores' => $by_student( [ 'type' => [ 'string', 'number' ] ], 'Points: a number, "*" (excused), "85%", a letter grade, or "" to clear' ),
				'comments' => $by_student( [ 'type' => 'string' ], 'Comments' ),
			],
			'required' => [ 'assignment_id' ],
			'additionalProperties' => false,
		],
	];

	return [
		'save_sections' => [
			'title' => 'Save attendance and grades of many sections',
			'description' => 'Save attendance and/or assignment grades for many sections at once, each as its own teacher: a whole period or a whole day in one call. ' .
				'By default all or nothing: if one section fails (outside the edit window, a student not in the section, a wrong code), nothing is saved and the error names the section. ' .
				'Returns a short summary per section (codes counted, absent students, office overrides, grades saved). ' .
				'Needs this connection\'s attendance permission for attendance, grades permission for grades.',
			'write' => 'sections',
			'teacher' => false,
			'properties' => [
				'date' => $date + [ 'description' => 'Date for every section that has none, YYYY-MM-DD. Omit for today (the school\'s date).' ],
				'sections' => [
					'type' => 'array',
					'minItems' => 1,
					'maxItems' => 400,
					'items' => [
						'type' => 'object',
						'properties' => [
							'teacher_id' => [ 'type' => 'integer', 'description' => 'Teacher to act as, from list_teachers.' ],
							'course_period_id' => [ 'type' => 'integer', 'description' => 'Section (course period) ID.' ],
							'date' => $date,
							'marking_period_id' => [ 'type' => 'integer', 'description' => 'Quarter of the grades. Omit for the current quarter.' ],
							'attendance' => $attendance,
							'grades' => $grades,
						],
						'required' => [ 'teacher_id', 'course_period_id' ],
						'additionalProperties' => false,
					],
				],
				'all_or_nothing' => [ 'type' => 'boolean', 'description' => 'true (default): one transaction, nothing saved if a section fails. false: save each section that works and list the ones that failed.' ],
			],
			'required' => [ 'sections' ],
			'callback' => 'TeacherMcpToolSaveSections',
		],
		'get_day_status' => [
			'title' => 'Get the day\'s status',
			'description' => 'Every section meeting on a date, for every teacher of this connection (or teacher_ids): students on the roster, ' .
				'whether attendance was taken, how many students have a teacher code, how many are absent, office codes, ' .
				'assignments due that day with how many students are graded, and assignments still to score. One call instead of one per section.',
			'write' => null,
			'teacher' => false,
			'properties' => [
				'date' => $date,
				'teacher_ids' => $teacher_ids,
			],
			'required' => [],
			'callback' => 'TeacherMcpToolDayStatus',
		],
		'list_unread_all' => [
			'title' => 'List unread messages of every teacher',
			'description' => 'Unread conversations of every teacher of this connection (or teacher_ids) at once: per teacher, the total unread and each unread conversation ' .
				'(thread_id, subject, unread count, last message). Teachers with nothing unread are only counted.',
			'messages' => true,
			'write' => null,
			'teacher' => false,
			'properties' => [ 'teacher_ids' => $teacher_ids ],
			'required' => [],
			'callback' => 'TeacherMcpToolUnreadAll',
		],
		'mark_messages_read' => [
			'title' => 'Mark a conversation read for several teachers',
			'description' => 'Mark a conversation read for each of these teachers (those in it). One call instead of one per teacher.',
			'messages' => true,
			'write' => 'messages',
			'teacher' => false,
			'properties' => [
				'thread_id' => [ 'type' => 'integer', 'description' => 'Conversation ID.' ],
				'teacher_ids' => $teacher_ids,
			],
			'required' => [ 'thread_id' ],
			'callback' => 'TeacherMcpToolMarkRead',
		],
		'list_intervention_updates' => [
			'title' => 'List new intervention log entries',
			'description' => 'Log notes and accommodations added since a time, in every intervention the teachers of this connection (or teacher_ids) are on the team of. ' .
				'Returns server_time: pass it as since next time to get only what is new.',
			'write' => null,
			'teacher' => false,
			'properties' => [
				'since' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (server time, as server_time returns it).' ],
				'teacher_ids' => $teacher_ids,
			],
			'required' => [ 'since' ],
			'callback' => 'TeacherMcpToolInterventionUpdates',
		],
	];
}

/**
 * Act as another teacher of the connector, within the same request
 *
 * @param array $connector  Connector.
 * @param int   $teacher_id Teacher.
 *
 * @throws TeacherMcpToolError
 */
function TeacherMcpSwitchTeacher( $connector, $teacher_id )
{
	global $_ROSARIO;

	unset(
		$_ROSARIO['User'],
		$_ROSARIO['Preferences'],
		$_ROSARIO['allow_edit'],
		$_SESSION['UserCoursePeriod']
	);

	TeacherMcpActAs( [ 'teacher_id' => (int) $teacher_id ], $connector );
}

/**
 * May the current teacher use the program? Asked to the database each time (AllowUse() keeps
 * its first answers for the whole request, whoever asked).
 *
 * @param string $modname Program.
 *
 * @return bool
 */
function _teacherMcpTeacherCan( $modname )
{
	$from = User( 'PROFILE_ID' ) != '' ?
		"profile_exceptions WHERE PROFILE_ID='" . (int) User( 'PROFILE_ID' ) . "'" :
		"staff_exceptions WHERE USER_ID='" . (int) User( 'STAFF_ID' ) . "'";

	return (bool) DBGetOne( "SELECT 1 FROM " . $from . "
		AND MODNAME='" . DBEscapeString( $modname ) . "'
		AND CAN_USE='Y'" );
}

/**
 * Teachers to cover: the connector's, or those of teacher_ids
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 *
 * @return array [ staff ID => name ]
 */
function _teacherMcpTeachersArg( $args, $connector )
{
	$teachers = TeacherMcpConnectorTeachers( $connector );

	$ids = _teacherMcpIntList( $args, 'teacher_ids' );

	if ( ! $ids )
	{
		return $teachers;
	}

	$out = [];

	foreach ( $ids as $id )
	{
		if ( ! isset( $teachers[ $id ] ) )
		{
			throw new TeacherMcpToolError( 'This connection does not act for teacher ' . $id . '.' );
		}

		$out[ $id ] = $teachers[ $id ];
	}

	return $out;
}

/**
 * Map by student ID ({"10073": 1}) from the arguments
 *
 * @param array  $args Arguments.
 * @param string $name Name.
 *
 * @throws TeacherMcpToolError
 *
 * @return array [ student ID => value ]
 */
function _teacherMcpByStudent( $args, $name )
{
	if ( ! isset( $args[ $name ] ) )
	{
		return [];
	}

	if ( ! is_array( $args[ $name ] ) )
	{
		throw new TeacherMcpToolError( $name . ' must be an object by student ID, like {"10073": ...}.' );
	}

	$out = [];

	foreach ( $args[ $name ] as $student_id => $value )
	{
		if ( ! ctype_digit( (string) $student_id ) || ! is_scalar( $value ) )
		{
			throw new TeacherMcpToolError( $name . ' must be an object by student ID, like {"10073": ...}.' );
		}

		$out[ (int) $student_id ] = $value;
	}

	return $out;
}

/**
 * Attendance to save, from "everyone default_code_id except..." or a list of entries
 *
 * Acts as the current teacher.
 *
 * @param int    $course_period_id Section.
 * @param string $date             ISO date.
 * @param array  $args             default_code_id, exceptions, comments, period_id, category_id, or entries.
 *
 * @throws TeacherMcpToolError
 *
 * @return array [ body for NextAttendanceSave(), summary ]
 */
function TeacherMcpAttendancePlan( $course_period_id, $date, $args )
{
	$period_id = TeacherMcpArgInt( $args, 'period_id' );

	$category_id = TeacherMcpArgInt( $args, 'category_id' );

	$attendance = NextAttendance( $course_period_id, $date, $period_id, $category_id );

	if ( ! $attendance['canTake'] )
	{
		throw new TeacherMcpToolError( 'Attendance cannot be taken: ' . implode( ' ', array_map( 'strip_tags', (array) $attendance['warnings'] ) ) );
	}

	$codes = [];

	foreach ( $attendance['codes'] as $code )
	{
		$codes[ $code['id'] ] = $code;
	}

	$students = [];

	foreach ( $attendance['students'] as $student )
	{
		$students[ $student['studentId'] ] = $student;
	}

	$entries = [];

	if ( isset( $args['entries'] ) )
	{
		foreach ( TeacherMcpArgList( $args, 'entries' ) as $entry )
		{
			$clean = [
				'studentId' => TeacherMcpArgInt( $entry, 'student_id', true ),
				'codeId' => TeacherMcpArgInt( $entry, 'code_id', true ),
			];

			if ( isset( $entry['comment'] ) )
			{
				$clean['comment'] = (string) $entry['comment'];
			}

			$entries[ $clean['studentId'] ] = $clean;
		}
	}
	else
	{
		$default = TeacherMcpArgInt( $args, 'default_code_id' );

		$exceptions = _teacherMcpByStudent( $args, 'exceptions' );

		$comments = _teacherMcpByStudent( $args, 'comments' );

		foreach ( array_keys( $exceptions + $comments ) as $student_id )
		{
			if ( ! isset( $students[ $student_id ] ) )
			{
				throw new TeacherMcpToolError( 'Student ' . $student_id . ' is not on the roster of section ' . $course_period_id . ' on ' . $date . '.' );
			}
		}

		foreach ( $students as $student_id => $student )
		{
			$code_id = isset( $exceptions[ $student_id ] ) ? (int) $exceptions[ $student_id ] :
				( $default ? $default : ( $student['codeId'] ? $student['codeId'] : $student['preselectedCodeId'] ) );

			if ( ! $code_id )
			{
				throw new TeacherMcpToolError( 'No code for student ' . $student_id . ' in section ' . $course_period_id . ': pass default_code_id.' );
			}

			$entries[ $student_id ] = [ 'studentId' => $student_id, 'codeId' => $code_id ];

			if ( isset( $comments[ $student_id ] ) )
			{
				$entries[ $student_id ]['comment'] = (string) $comments[ $student_id ];
			}
		}
	}

	if ( ! $entries )
	{
		throw new TeacherMcpToolError( 'Section ' . $course_period_id . ' has no students on ' . $date . '.' );
	}

	$count = $absent = $office = [];

	foreach ( $entries as $student_id => $entry )
	{
		if ( ! isset( $codes[ $entry['codeId'] ] ) )
		{
			throw new TeacherMcpToolError( 'Code ' . $entry['codeId'] . ' is not an attendance code of section ' . $course_period_id .
				'. Codes: ' . implode( ', ', array_map( function( $c )
				{
					return $c['id'] . ' (' . $c['shortName'] . ')';
				}, $codes ) ) . '.' );
		}

		$code = $codes[ $entry['codeId'] ];

		$count[ $code['shortName'] ] = issetVal( $count[ $code['shortName'] ], 0 ) + 1;

		$name = isset( $students[ $student_id ] ) ? $students[ $student_id ]['name'] : (string) $student_id;

		$office_code = isset( $students[ $student_id ] ) ? $students[ $student_id ]['office'] : null;

		if ( $office_code )
		{
			// The office's code stays: it is what counts.
			$office[] = [ 'student_id' => $student_id, 'name' => $name, 'office_code' => $office_code['shortName'] ];
		}
		elseif ( $code['stateCode'] === 'A' )
		{
			$absent[] = $name;
		}
	}

	return [
		[
			'coursePeriodId' => $course_period_id,
			'date' => $date,
			'periodId' => $attendance['periodId'],
			'categoryId' => $attendance['categoryId'],
			'entries' => array_values( $entries ),
		],
		[
			'saved' => count( $entries ),
			'codes' => $count,
			'absent' => $absent,
			'office_overrides' => $office,
		],
	];
}

/**
 * Grade entries for NextGradebookSave() from [ { assignment_id, scores, comments } ]
 *
 * @param array $items Grades items.
 *
 * @throws TeacherMcpToolError
 *
 * @return array Entries.
 */
function TeacherMcpGradeEntries( $items )
{
	$grades = [];

	foreach ( $items as $item )
	{
		if ( ! is_array( $item ) )
		{
			throw new TeacherMcpToolError( 'Each grades entry must be an object with assignment_id and scores.' );
		}

		$assignment_id = TeacherMcpArgInt( $item, 'assignment_id', true );

		$scores = _teacherMcpByStudent( $item, 'scores' );

		$comments = _teacherMcpByStudent( $item, 'comments' );

		foreach ( array_keys( $scores + $comments ) as $student_id )
		{
			$entry = [ 'studentId' => $student_id, 'assignmentId' => $assignment_id ];

			if ( array_key_exists( $student_id, $scores ) )
			{
				$entry['points'] = $scores[ $student_id ] === null ? '' : (string) $scores[ $student_id ];
			}

			if ( array_key_exists( $student_id, $comments ) )
			{
				$entry['comment'] = (string) $comments[ $student_id ];
			}

			$grades[] = $entry;
		}
	}

	return $grades;
}

/**
 * Error text for a section of a batch
 *
 * @param Exception $e Error.
 *
 * @return string
 */
function _teacherMcpErrorText( $e )
{
	return $e instanceof NextApiError ? TeacherMcpNextErrorText( $e ) : $e->getMessage();
}

/**
 * save_sections
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 *
 * @return array
 */
function TeacherMcpToolSaveSections( $args, $connector )
{
	$sections = TeacherMcpArgList( $args, 'sections' );

	if ( ! $sections || count( $sections ) > 400 )
	{
		throw new TeacherMcpToolError( 'sections must hold 1 to 400 sections.' );
	}

	$default_date = TeacherMcpArgDate( $args, 'date' );

	$atomic = ! isset( $args['all_or_nothing'] ) || ! empty( $args['all_or_nothing'] );

	if ( $atomic )
	{
		// One transaction: the Next saves join it (NextTransStart()).
		$GLOBALS['next_api_batch_trans'] = true;

		db_trans_start();
	}

	$done = $failed = [];

	foreach ( $sections as $i => $section )
	{
		$teacher_id = TeacherMcpArgInt( $section, 'teacher_id' );

		$course_period_id = TeacherMcpArgInt( $section, 'course_period_id' );

		try
		{
			if ( ! $teacher_id || ! $course_period_id )
			{
				throw new TeacherMcpToolError( 'teacher_id and course_period_id are required.' );
			}

			if ( empty( $section['attendance'] ) && empty( $section['grades'] ) )
			{
				throw new TeacherMcpToolError( 'Nothing to save: give attendance and/or grades.' );
			}

			TeacherMcpSwitchTeacher( $connector, $teacher_id );

			$date = isset( $section['date'] ) ? TeacherMcpArgDate( $section, 'date' ) : $default_date;

			$result = [ 'teacher_id' => $teacher_id, 'course_period_id' => $course_period_id, 'date' => $date ];

			if ( ! empty( $section['attendance'] ) )
			{
				if ( $connector['CAN_ATTENDANCE'] !== 'Y' )
				{
					throw new TeacherMcpToolError( 'This connection is not allowed to take attendance.' );
				}

				if ( ! _teacherMcpTeacherCan( 'Attendance/TakeAttendance.php' ) )
				{
					throw new TeacherMcpToolError( 'This teacher may not take attendance in RosarioSIS.' );
				}

				if ( ! is_array( $section['attendance'] ) )
				{
					throw new TeacherMcpToolError( 'attendance must be an object.' );
				}

				list( $body, $summary ) = TeacherMcpAttendancePlan( $course_period_id, $date, $section['attendance'] );

				NextAttendanceSave( $body, false );

				$result['attendance'] = $summary;
			}

			if ( ! empty( $section['grades'] ) )
			{
				if ( $connector['CAN_GRADES'] !== 'Y' )
				{
					throw new TeacherMcpToolError( 'This connection is not allowed to change grades.' );
				}

				if ( ! _teacherMcpTeacherCan( 'Grades/Grades.php' ) )
				{
					throw new TeacherMcpToolError( 'This teacher may not enter grades in RosarioSIS.' );
				}

				$grades = TeacherMcpGradeEntries( TeacherMcpArgList( $section, 'grades' ) );

				if ( $grades )
				{
					NextGradebookSave( [
						'coursePeriodId' => $course_period_id,
						'markingPeriodId' => TeacherMcpArgInt( $section, 'marking_period_id' ),
						'grades' => $grades,
					], false );
				}

				$result['grades'] = [ 'saved' => count( $grades ) ];
			}

			$done[] = $result;
		}
		catch ( Exception $e )
		{
			if ( ! ( $e instanceof TeacherMcpToolError ) && ! ( $e instanceof NextApiError ) )
			{
				throw $e;
			}

			$where = 'Section #' . ( $i + 1 ) . ' (teacher ' . $teacher_id . ', section ' . $course_period_id . ')';

			if ( $atomic )
			{
				db_trans_rollback();

				$GLOBALS['next_api_batch_trans'] = false;

				throw new TeacherMcpToolError( 'Nothing was saved. ' . $where . ': ' . _teacherMcpErrorText( $e ) );
			}

			$failed[] = [
				'index' => $i,
				'teacher_id' => $teacher_id,
				'course_period_id' => $course_period_id,
				'error' => _teacherMcpErrorText( $e ),
			];
		}
	}

	if ( $atomic )
	{
		db_trans_commit();

		$GLOBALS['next_api_batch_trans'] = false;
	}

	return [
		'saved_sections' => count( $done ),
		'failed_sections' => count( $failed ),
		'sections' => $done,
		'failed' => $failed,
	];
}

/**
 * get_day_status
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolDayStatus( $args, $connector )
{
	$date = TeacherMcpArgDate( $args, 'date' );

	$teachers = [];

	$totals = [ 'sections' => 0, 'attendance_to_take' => 0, 'attendance_taken' => 0, 'assignments_due' => 0, 'assignments_due_fully_graded' => 0 ];

	$school_day = null;

	foreach ( _teacherMcpTeachersArg( $args, $connector ) as $teacher_id => $name )
	{
		try
		{
			TeacherMcpSwitchTeacher( $connector, $teacher_id );

			$center = NextTeachingCenter( $date );
		}
		catch ( Exception $e )
		{
			if ( ! ( $e instanceof TeacherMcpToolError ) && ! ( $e instanceof NextApiError ) )
			{
				throw $e;
			}

			$teachers[] = [ 'teacher_id' => $teacher_id, 'name' => $name, 'error' => _teacherMcpErrorText( $e ) ];

			continue;
		}

		if ( $school_day === null )
		{
			$school_day = $center['schoolDay'];
		}

		$sections = [];

		foreach ( $center['sections'] as $item )
		{
			$cp = (int) $item['coursePeriodId'];

			$status = [
				'course_period_id' => $cp,
				'period' => $item['period'],
				'period_id' => $item['periodId'],
				'course' => $item['courseTitle'] . ( $item['sectionCode'] !== '' ? ' (' . $item['sectionCode'] . ')' : '' ),
				'students' => $item['students'],
				'attendance' => null,
				'due_today' => [],
				'to_score' => $item['gradebook'] ? $item['gradebook']['toScore'] : null,
			];

			if ( $item['attendance'] )
			{
				$counts = DBGet( "SELECT COUNT(ap.ATTENDANCE_TEACHER_CODE) AS SAVED,
					COUNT(CASE WHEN ap.ADMIN='Y' AND ap.ATTENDANCE_CODE IS NOT NULL THEN 1 END) AS OFFICE,
					COUNT(CASE WHEN ac.STATE_CODE='A' THEN 1 END) AS ABSENT
					FROM attendance_period ap
					LEFT JOIN attendance_codes ac ON ac.ID=ap.ATTENDANCE_CODE
					WHERE ap.SCHOOL_DATE='" . $date . "'
					AND ap.PERIOD_ID='" . (int) $item['periodId'] . "'
					AND ap.STUDENT_ID IN (SELECT ss.STUDENT_ID
						FROM schedule ss
						WHERE ss.COURSE_PERIOD_ID='" . $cp . "'
						AND ss.START_DATE<='" . $date . "'
						AND (ss.END_DATE IS NULL OR ss.END_DATE>='" . $date . "'))" );

				$status['attendance'] = [
					'taken' => $item['attendance']['taken'],
					'saved' => (int) $counts[1]['SAVED'],
					'absent' => (int) $counts[1]['ABSENT'],
					'office' => (int) $counts[1]['OFFICE'],
				];

				$totals['attendance_to_take']++;

				if ( $item['attendance']['taken'] )
				{
					$totals['attendance_taken']++;
				}
			}

			if ( $item['gradebook'] )
			{
				$due = DBGet( "SELECT ga.ASSIGNMENT_ID,ga.TITLE,ga.POINTS,
					(SELECT COUNT(1) FROM gradebook_grades gg
						WHERE gg.ASSIGNMENT_ID=ga.ASSIGNMENT_ID
						AND gg.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
						AND gg.POINTS IS NOT NULL) AS GRADED
					FROM course_periods cp
					JOIN gradebook_assignments ga ON ga.STAFF_ID=cp.TEACHER_ID
						AND (ga.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
							OR (ga.COURSE_PERIOD_ID IS NULL AND ga.COURSE_ID=cp.COURSE_ID))
					WHERE cp.COURSE_PERIOD_ID='" . $cp . "'
					AND ga.DUE_DATE='" . $date . "'
					ORDER BY ga.ASSIGNMENT_ID" );

				foreach ( (array) $due as $assignment )
				{
					$status['due_today'][] = [
						'assignment_id' => (int) $assignment['ASSIGNMENT_ID'],
						'title' => $assignment['TITLE'],
						'points' => (float) $assignment['POINTS'],
						'graded' => (int) $assignment['GRADED'],
					];

					$totals['assignments_due']++;

					if ( (int) $assignment['GRADED'] >= $item['students'] )
					{
						$totals['assignments_due_fully_graded']++;
					}
				}
			}

			$sections[] = $status;
		}

		$totals['sections'] += count( $sections );

		$teachers[] = [ 'teacher_id' => $teacher_id, 'name' => $name, 'sections' => $sections ];
	}

	return [
		'date' => $date,
		'school_day' => $school_day,
		'totals' => $totals,
		'teachers' => $teachers,
	];
}

/**
 * list_unread_all
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolUnreadAll( $args, $connector )
{
	$out = [];

	$none = 0;

	foreach ( _teacherMcpTeachersArg( $args, $connector ) as $teacher_id => $name )
	{
		TeacherMcpSwitchTeacher( $connector, $teacher_id );

		$result = NextMsgThreads( 'all', '', true, 100 );

		if ( ! $result['unread'] )
		{
			$none++;

			continue;
		}

		$out[] = [
			'teacher_id' => $teacher_id,
			'name' => $name,
			'unread_total' => $result['unread'],
			'conversations' => array_map( function( $t )
			{
				return [
					'thread_id' => $t['id'],
					'subject' => $t['subject'],
					'unread' => $t['unread'],
					'last_message_at' => $t['lastMessageAt'],
					'last_message' => $t['last'] ? ( $t['last']['mine'] ? 'The teacher' : $t['last']['name'] ) . ': ' . $t['last']['body'] : null,
				];
			}, $result['threads'] ),
		];
	}

	return [ 'teachers_with_unread' => $out, 'teachers_with_nothing_unread' => $none ];
}

/**
 * mark_messages_read
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @return array
 */
function TeacherMcpToolMarkRead( $args, $connector )
{
	$thread_id = TeacherMcpArgInt( $args, 'thread_id', true );

	$marked = $not_in = [];

	foreach ( _teacherMcpTeachersArg( $args, $connector ) as $teacher_id => $name )
	{
		TeacherMcpSwitchTeacher( $connector, $teacher_id );

		try
		{
			NextMsgThread( $thread_id, true );

			$marked[] = $teacher_id;
		}
		catch ( NextApiError $e )
		{
			// Not in the conversation.
			$not_in[] = $teacher_id;
		}
	}

	return [ 'thread_id' => $thread_id, 'marked_read_for' => $marked, 'not_in_conversation' => $not_in ];
}

/**
 * list_intervention_updates
 *
 * @param array $args      Arguments.
 * @param array $connector Connector.
 *
 * @throws TeacherMcpToolError
 *
 * @return array
 */
function TeacherMcpToolInterventionUpdates( $args, $connector )
{
	$since = isset( $args['since'] ) && is_string( $args['since'] ) ? trim( $args['since'] ) : '';

	if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $since )
		|| strtotime( $since ) === false )
	{
		throw new TeacherMcpToolError( 'since must be YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.' );
	}

	$server_time = DBGetOne( "SELECT TO_CHAR(CURRENT_TIMESTAMP,'YYYY-MM-DD HH24:MI:SS')" );

	$interventions = [];

	foreach ( _teacherMcpTeachersArg( $args, $connector ) as $teacher_id => $name )
	{
		TeacherMcpSwitchTeacher( $connector, $teacher_id );

		foreach ( NextInterventions( 'all' )['interventions'] as $iv )
		{
			$interventions[ $iv['id'] ] = $iv;
		}
	}

	$updates = [];

	if ( $interventions )
	{
		$ids = implode( ',', array_map( 'intval', array_keys( $interventions ) ) );

		$rows = DBGet( "SELECT 'note' AS KIND,n.ID,n.INTERVENTION_ID,n.STAFF_ID,n.BODY,
			TO_CHAR(n.CREATED_AT,'YYYY-MM-DD HH24:MI:SS') AS CREATED_AT
			FROM next_intervention_notes n
			WHERE n.INTERVENTION_ID IN (" . $ids . ")
			AND n.CREATED_AT>'" . $since . "'
			UNION ALL
			SELECT 'accommodation',a.ID,a.INTERVENTION_ID,a.STAFF_ID,a.BODY,
			TO_CHAR(a.CREATED_AT,'YYYY-MM-DD HH24:MI:SS')
			FROM next_intervention_accommodations a
			WHERE a.INTERVENTION_ID IN (" . $ids . ")
			AND a.CREATED_AT>'" . $since . "'
			ORDER BY CREATED_AT,ID" );

		$staff = _nextIvStaff( array_column( (array) $rows, 'STAFF_ID' ) );

		foreach ( (array) $rows as $row )
		{
			$id = (int) $row['INTERVENTION_ID'];

			if ( ! isset( $updates[ $id ] ) )
			{
				$iv = $interventions[ $id ];

				$updates[ $id ] = [
					'intervention_id' => $id,
					'student_id' => $iv['studentId'],
					'student' => $iv['name'],
					'status' => $iv['status'],
					'notes' => [],
					'accommodations' => [],
				];
			}

			$entry = [
				'at' => $row['CREATED_AT'],
				'by' => isset( $staff[ (int) $row['STAFF_ID'] ] ) ? $staff[ (int) $row['STAFF_ID'] ]['name'] : null,
				'text' => $row['BODY'],
			];

			$updates[ $id ][ $row['KIND'] === 'note' ? 'notes' : 'accommodations' ][] = $entry;
		}
	}

	return [
		'since' => $since,
		'server_time' => $server_time,
		'interventions' => array_values( $updates ),
	];
}
