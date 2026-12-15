<?php
/**
 * Teacher MCP: student interventions (Next > Interventions), as a teacher
 *
 * The teacher's interventions: those whose team they are on (case manager,
 * intervenist or teacher of one of the student's current classes). Read one,
 * write in its log, and, case manager or intervenist only, add accommodations.
 * Opening, closing and the team are for administrators, in Next.
 *
 * @package Teacher MCP plugin
 */

/**
 * Intervention tool definitions, merged into TeacherMcpTools()
 *
 * write: 'interventions', allowed on every connector: the team is the check.
 *
 * @return array
 */
function TeacherMcpInterventionTools()
{
	$id = [ 'type' => 'integer', 'description' => 'Intervention ID, from list_interventions.' ];

	return [
		'list_interventions' => [
			'title' => 'List interventions',
			'description' => 'Student interventions the teacher is on the team of (case manager, intervenist, or teacher of the student): student, start date, case manager, number of log notes and the last one.',
			'write' => null,
			'properties' => [
				'status' => [ 'type' => 'string', 'enum' => [ 'open', 'closed', 'all' ], 'description' => 'Open (default), closed or all.' ],
				'query' => [ 'type' => 'string', 'description' => 'Student name or student ID.' ],
			],
			'required' => [],
			'callback' => 'TeacherMcpToolListInterventions',
		],
		'get_intervention' => [
			'title' => 'Get an intervention',
			'description' => 'One intervention: the student (Program, Position), Dorm, DA, Ohana, the team, the accommodations, the log (newest first) and ' .
				'the grade of each class this quarter with their average. can.accommodations tells whether the teacher may add accommodations.',
			'write' => null,
			'properties' => [ 'intervention_id' => $id ],
			'required' => [ 'intervention_id' ],
			'callback' => 'TeacherMcpToolGetIntervention',
		],
		'add_intervention_note' => [
			'title' => 'Add a note to an intervention log',
			'description' => 'Post a note in the intervention\'s log, as the teacher. Notes cannot be edited or deleted afterwards: confirm the text with the user first. Open interventions only.',
			'write' => 'interventions',
			'properties' => [
				'intervention_id' => $id,
				'text' => [ 'type' => 'string', 'description' => 'The note (plain text, up to 10,000 characters).' ],
			],
			'required' => [ 'intervention_id', 'text' ],
			'callback' => 'TeacherMcpToolInterventionNote',
		],
		'add_intervention_accommodation' => [
			'title' => 'Add an accommodation',
			'description' => 'Add an accommodation to the intervention, as the teacher. Only its case manager and intervenists can (see can.accommodations in get_intervention). Open interventions only.',
			'write' => 'interventions',
			'properties' => [
				'intervention_id' => $id,
				'text' => [ 'type' => 'string', 'description' => 'The accommodation (up to 500 characters), e.g. "Extended time on tests".' ],
			],
			'required' => [ 'intervention_id', 'text' ],
			'callback' => 'TeacherMcpToolInterventionAccommodation',
		],
	];
}

/**
 * The intervention, without what only Next's screens need
 *
 * @param array $iv NextIntervention().
 *
 * @return array
 */
function _teacherMcpIntervention( $iv )
{
	unset( $iv['staff'], $iv['student']['photo'] );

	$iv['can'] = [
		'note' => $iv['can']['note'],
		'accommodations' => $iv['can']['accommodations'],
	];

	return $iv;
}

/**
 * list_interventions
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolListInterventions( $args )
{
	$status = isset( $args['status'] ) && in_array( $args['status'], [ 'open', 'closed', 'all' ], true ) ? $args['status'] : 'open';

	$list = NextInterventions( $status, isset( $args['query'] ) && is_scalar( $args['query'] ) ? (string) $args['query'] : '' );

	return [ 'interventions' => $list['interventions'] ];
}

/**
 * get_intervention
 *
 * @param array $args Arguments.
 *
 * @return array
 */
function TeacherMcpToolGetIntervention( $args )
{
	$id = TeacherMcpArgInt( $args, 'intervention_id', true );

	$iv = _teacherMcpIntervention( NextIntervention( $id ) );

	$grades = NextInterventionGrades( $id, 0 );

	$iv['grades'] = [
		'quarter' => $grades['markingPeriod']['title'],
		'average' => $grades['average'],
		'courses' => array_map( function( $course )
		{
			return [
				'course_period_id' => $course['coursePeriodId'],
				'period' => $course['period'],
				'course' => $course['courseTitle'],
				'teacher' => $course['teacher'],
				'percent' => $course['percent'],
				'letter' => $course['letter'],
			];
		}, $grades['courses'] ),
	];

	return $iv;
}

/**
 * add_intervention_note
 *
 * @param array $args Arguments.
 *
 * @return array The intervention after.
 */
function TeacherMcpToolInterventionNote( $args )
{
	return _teacherMcpIntervention( NextInterventionNote( [
		'id' => TeacherMcpArgInt( $args, 'intervention_id', true ),
		'body' => isset( $args['text'] ) && is_scalar( $args['text'] ) ? (string) $args['text'] : '',
	] ) );
}

/**
 * add_intervention_accommodation
 *
 * @param array $args Arguments.
 *
 * @return array The intervention after.
 */
function TeacherMcpToolInterventionAccommodation( $args )
{
	return _teacherMcpIntervention( NextInterventionAccommodation( [
		'id' => TeacherMcpArgInt( $args, 'intervention_id', true ),
		'body' => isset( $args['text'] ) && is_scalar( $args['text'] ) ? (string) $args['text'] : '',
	] ) );
}
