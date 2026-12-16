<?php
/**
 * Section Board (admin): every section that meets one period (Ohana by default),
 * grouped by course, with its students on a date; move students between them.
 *
 * A move is a Quick Swap (QuickSwap.fnc.php) on the board's date: the old section
 * is dropped the day before, the new one starts that day. Several moves are
 * checked first and then saved together, all or nothing.
 *
 * Follows Scheduling > Schedule permissions: use to look, edit to move.
 * Requires Student.fnc.php, AdminStudents.fnc.php, Section.fnc.php and QuickSwap.fnc.php.
 *
 * @package Next plugin
 */

/**
 * The school's periods
 *
 * @return array [ { periodId, title, shortName } ]
 */
function _nextBoardPeriods()
{
	$periods_RET = DBGet( "SELECT PERIOD_ID,TITLE,SHORT_NAME
		FROM school_periods
		WHERE SYEAR='" . UserSyear() . "'
		AND SCHOOL_ID='" . UserSchool() . "'
		ORDER BY SORT_ORDER IS NULL,SORT_ORDER,TITLE" );

	return array_values( array_map( function( $period )
	{
		return [
			'periodId' => (int) $period['PERIOD_ID'],
			'title' => $period['TITLE'],
			'shortName' => $period['SHORT_NAME'] ?: $period['TITLE'],
		];
	}, (array) $periods_RET ) );
}

/**
 * Sections that meet the period, with a term running on the date
 *
 * @param int    $period_id Period ID.
 * @param string $date      Date.
 *
 * @return array Course period IDs.
 */
function _nextBoardSectionIds( $period_id, $date )
{
	return array_map( 'intval', array_column( (array) DBGet( "SELECT DISTINCT cp.COURSE_PERIOD_ID
		FROM course_periods cp
		JOIN course_period_school_periods cpsp ON cpsp.COURSE_PERIOD_ID=cp.COURSE_PERIOD_ID
		JOIN school_marking_periods mp ON mp.MARKING_PERIOD_ID=cp.MARKING_PERIOD_ID
		WHERE cp.SYEAR='" . UserSyear() . "'
		AND cp.SCHOOL_ID='" . UserSchool() . "'
		AND cpsp.PERIOD_ID='" . (int) $period_id . "'
		AND mp.START_DATE<='" . $date . "'
		AND mp.END_DATE>='" . $date . "'" ), 'COURSE_PERIOD_ID' ) );
}

/**
 * The board: the period's courses, their sections and the students in each on the date
 *
 * @param int    $period_id Period ID; 0: the Ohana period (short name O, or titled Ohana), else the first with sections.
 * @param string $date      Date; empty: today.
 *
 * @return array { today, date, canEdit, periods, periodId, courses: [ { courseId, title, subject, sections: [ section + seats, students ] } ] }
 */
function NextBoard( $period_id, $date )
{
	_nextQuickSwapAllowed();

	NextAdminStudentsAllowed();

	$today = DBDate();

	$date = $date ?: $today;

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	$periods = _nextBoardPeriods();

	$ids = array_column( $periods, 'periodId' );

	if ( ! in_array( (int) $period_id, $ids, true ) )
	{
		$period_id = 0;

		foreach ( $periods as $period )
		{
			if ( preg_match( '/^(o|ohana)$/i', trim( $period['shortName'] ) )
				|| preg_match( '/\bohana\b/i', $period['title'] ) )
			{
				$period_id = $period['periodId'];

				break;
			}
		}

		if ( ! $period_id )
		{
			foreach ( $ids as $id )
			{
				if ( _nextBoardSectionIds( $id, $date ) )
				{
					$period_id = $id;

					break;
				}
			}
		}
	}

	$sections = $period_id ? _nextQuickSwapSections( _nextBoardSectionIds( $period_id, $date ) ) : [];

	$students = [];

	if ( $sections )
	{
		$students_RET = DBGet( "SELECT s.COURSE_PERIOD_ID,st.STUDENT_ID,st.FIRST_NAME,st.LAST_NAME,
			(SELECT gl.SHORT_NAME FROM student_enrollment se
				JOIN school_gradelevels gl ON gl.ID=se.GRADE_ID
				WHERE se.STUDENT_ID=st.STUDENT_ID
				AND se.SYEAR=s.SYEAR
				AND se.SCHOOL_ID=s.SCHOOL_ID
				ORDER BY se.START_DATE DESC
				LIMIT 1) AS GRADE
			FROM schedule s
			JOIN students st ON st.STUDENT_ID=s.STUDENT_ID
			WHERE s.COURSE_PERIOD_ID IN (" . implode( ',', array_keys( $sections ) ) . ")
			AND s.SYEAR='" . UserSyear() . "'
			AND s.SCHOOL_ID='" . UserSchool() . "'
			AND s.START_DATE<='" . $date . "'
			AND (s.END_DATE IS NULL OR s.END_DATE>='" . $date . "')
			AND EXISTS(SELECT 1 FROM student_enrollment se
				WHERE se.STUDENT_ID=s.STUDENT_ID
				AND se.SYEAR=s.SYEAR
				AND se.SCHOOL_ID=s.SCHOOL_ID
				AND se.START_DATE<='" . $date . "'
				AND (se.END_DATE IS NULL OR se.END_DATE>='" . $date . "'))
			ORDER BY LOWER(st.LAST_NAME),LOWER(st.FIRST_NAME),st.STUDENT_ID" );

		foreach ( (array) $students_RET as $row )
		{
			$students[ (int) $row['COURSE_PERIOD_ID'] ][ (int) $row['STUDENT_ID'] ] = [
				'studentId' => (int) $row['STUDENT_ID'],
				'firstName' => $row['FIRST_NAME'],
				'lastName' => $row['LAST_NAME'],
				'grade' => $row['GRADE'],
			];
		}
	}

	$courses = [];

	foreach ( $sections as $id => $section )
	{
		$row = $section['_row'];

		$course_id = $section['courseId'];

		if ( ! isset( $courses[ $course_id ] ) )
		{
			$courses[ $course_id ] = [
				'courseId' => $course_id,
				'title' => $section['courseTitle'],
				'subject' => $section['subject'],
				'sections' => [],
			];
		}

		$total = $row['TOTAL_SEATS'] !== null && $row['TOTAL_SEATS'] !== '' ? (int) $row['TOTAL_SEATS'] : null;

		$meeting = current( array_filter( $section['meetings'], function( $m ) use ( $period_id )
		{
			return $m['periodId'] === (int) $period_id;
		} ) );

		$courses[ $course_id ]['sections'][] = [
			'coursePeriodId' => $id,
			'sectionCode' => $section['sectionCode'],
			'teacher' => $section['teacher'],
			'room' => $section['room'],
			'term' => $section['term']['shortName'],
			'days' => $meeting ? $meeting['days'] : '',
			'seats' => $total,
			'students' => array_values( issetVal( $students[ $id ], [] ) ),
		];
	}

	foreach ( $courses as &$course )
	{
		usort( $course['sections'], function( $a, $b )
		{
			return [ $a['sectionCode'], $a['teacher'] ] <=> [ $b['sectionCode'], $b['teacher'] ];
		} );
	}

	unset( $course );

	$courses = array_values( $courses );

	usort( $courses, function( $a, $b )
	{
		return strnatcasecmp( $a['title'], $b['title'] );
	} );

	return [
		'today' => $today,
		'date' => $date,
		'canEdit' => AllowEdit( 'Scheduling/Schedule.php' ),
		'periods' => $periods,
		'periodId' => (int) $period_id,
		'courses' => $courses,
	];
}

/**
 * Move students between sections of the period on the date, all or nothing
 *
 * Every move is checked first (as Quick Swap does); if any cannot be done,
 * nothing is saved and the failed ones are listed.
 *
 * @param array $body { periodId, date, moves: [ { studentId, fromCoursePeriodId, toCoursePeriodId } ] }.
 *
 * @return array { ok, moved }
 */
function NextBoardMove( $body )
{
	global $next_api_throw;

	_nextQuickSwapAllowed( true );

	$period_id = (int) issetVal( $body['periodId'] );
	$date = (string) issetVal( $body['date'], '' );
	$moves = issetVal( $body['moves'] );

	if ( ! NextApiIsDate( $date ) )
	{
		NextApiSend( 400, [ 'error' => 'bad_date' ] );
	}

	if ( ! is_array( $moves ) || ! $moves || count( $moves ) > 500 )
	{
		NextApiSend( 400, [ 'error' => 'bad_moves' ] );
	}

	$seen = [];

	foreach ( $moves as $move )
	{
		$student_id = (int) issetVal( $move['studentId'] );

		if ( ! $student_id || isset( $seen[ $student_id ] ) )
		{
			NextApiSend( 400, [ 'error' => 'bad_moves' ] );
		}

		$seen[ $student_id ] = true;
	}

	$sql = '';

	$failed = [];

	$throw = $next_api_throw;

	$next_api_throw = true;

	try
	{
		foreach ( $moves as $move )
		{
			try
			{
				$swap = _nextQuickSwapPlan( [
					'studentId' => (int) issetVal( $move['studentId'] ),
					'fromCoursePeriodId' => (int) issetVal( $move['fromCoursePeriodId'] ),
					'toCoursePeriodId' => (int) issetVal( $move['toCoursePeriodId'] ),
					'periodId' => $period_id,
					'date' => $date,
				] );

				$sql .= $swap['sql'];
			}
			catch ( NextApiError $e )
			{
				$failed[] = [
					'studentId' => (int) issetVal( $move['studentId'] ),
					'error' => (string) issetVal( $e->body['error'], 'error' ),
				];
			}
		}
	}
	finally
	{
		$next_api_throw = $throw;
	}

	if ( $failed )
	{
		NextApiSend( 409, [ 'error' => 'moves_failed', 'failed' => $failed ] );
	}

	// One query: PostgreSQL runs it as one transaction, all or nothing.
	DBQuery( $sql );

	return [ 'ok' => true, 'moved' => count( $moves ) ];
}
