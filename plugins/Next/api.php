<?php
/**
 * Next portal JSON API
 *
 * The Next portal (static app served at /next/) calls this endpoint with the
 * user's RosarioSIS session cookie: same origin, same login, same permissions.
 * RosarioSIS is booted in full (Warehouse.php), so reads and writes use core
 * functions, including DBDate() and its sim date.
 *
 * GET  api.php?action=session
 * POST api.php?action=context          { syear }  Switch school year (as the classic menu does); answers the session
 * POST api.php?action=first-login       { password }
 * GET  api.php?action=teaching-center&date=YYYY-MM-DD
 * GET  api.php?action=attendance&cp=ID&date=YYYY-MM-DD[&period=ID][&category=ID]
 * POST api.php?action=attendance        { coursePeriodId, date, periodId, categoryId, entries }
 * GET  api.php?action=gradebook&cp=ID[&mp=ID]
 * POST api.php?action=gradebook         { coursePeriodId, markingPeriodId, grades }
 * GET  api.php?action=assignment&cp=ID&mp=ID&id=ID
 * POST api.php?action=assignment        { coursePeriodId, markingPeriodId, id, title, ... }
 * POST api.php?action=assignment-delete { coursePeriodId, markingPeriodId, id }
 * POST api.php?action=assignment-type   { coursePeriodId, markingPeriodId, id, title, sortOrder, color, percent }
 * POST api.php?action=assignment-type-delete { coursePeriodId, markingPeriodId, id }
 * POST api.php?action=gradebook-weight  { coursePeriodId, markingPeriodId, weighted }
 * GET  api.php?action=final-grades&cp=ID[&mp=ID]
 * POST api.php?action=final-grades      { coursePeriodId, markingPeriodId, grades }
 * GET  api.php?action=roster&cp=ID
 * GET  api.php?action=student&id=ID[&cp=ID]
 * GET  api.php?action=sections
 *
 * Admins:
 * GET  api.php?action=master-schedule[&mp=ID]
 * GET  api.php?action=master-section&cp=ID[&mp=ID]
 * GET  api.php?action=students[&q=TEXT][&grade=ID][&inactive=1]
 * GET  api.php?action=student-profile&id=ID
 * GET  api.php?action=student-grades&id=ID[&mp=ID]
 * GET  api.php?action=student-course&id=ID&cp=ID[&mp=ID]
 * GET  api.php?action=on-track[&grade=ID][&mp=ID]
 *
 * Admins, section planning (load plans, teacher requirements, one-off sections):
 * GET  api.php?action=roll-users         Users of a school year not in the next one yet, and those changed since Rollover
 * POST api.php?action=roll-users-apply   { staffIds, updateIds, departments } copy them (RollUsers.fnc.php)
 * GET  api.php?action=plans
 * POST api.php?action=plan-create       { title, notes }
 * POST api.php?action=plan-rename       { id, title, notes }
 * POST api.php?action=plan-delete       { id, token }
 * GET  api.php?action=plan&id=ID[&token=LOCK]
 * POST api.php?action=plan-lock         { id, token, takeover }
 * POST api.php?action=plan-heartbeat    { id, token }
 * POST api.php?action=plan-unlock       { id, token }
 * POST api.php?action=plan-sections     { id, token, ops }
 * GET  api.php?action=plan-preview&id=ID[&token=LOCK]
 * POST api.php?action=plan-load         { id, token }
 * GET  api.php?action=teacher-rules
 * POST api.php?action=teacher-rules     { staffId, minSections, ..., remove }
 * GET  api.php?action=section-options
 * POST api.php?action=section-create    { courseId, termId, periodId, teacherId }
 *
 * Admins, graduation requirements (per school):
 * GET  api.php?action=grad-setup
 * POST api.php?action=grad-lists        { groups?, tags? }
 * POST api.php?action=grad-courses      { courses: [ { courseId, groupId, tagIds, repeatable, inherit? } ] }
 * GET  api.php?action=grad-plan&id=ID
 * POST api.php?action=grad-plan         { id?, title, description, totalCredits, requirements }
 * POST api.php?action=grad-plan-delete  { id }
 * GET  api.php?action=grad-students[&grade=ID][&plan=ID|-1][&q=TEXT]
 * POST api.php?action=grad-assign       { studentIds, planId }
 * GET  api.php?action=grad-audit&id=ID[&plan=ID]
 * GET  api.php?action=grad-report[&grade=ID]    8th or 12th grade class: who graduates, GPA, class rank
 *
 * Teachers and admins, internal messages (Messaging.fnc.php):
 * GET  api.php?action=messages[&box=inbox|starred|sent|archived|all][&q=TEXT][&unread=1]
 * GET  api.php?action=message-thread&id=ID      Marks it read
 * POST api.php?action=message-send      { threadId, body } reply, or { subject, staffIds, departmentIds, body } new
 * POST api.php?action=message-archive   { threadId, archived }
 * POST api.php?action=message-star      { threadId, starred }
 * GET  api.php?action=message-students&ids=1,2,3   Which numbers are students the user may open
 * GET  api.php?action=message-student-teachers&id=ID   A student's teachers, to write to them all
 * (message-send also takes studentIds: the teachers of those students; accountIds: student accounts.)
 * GET  api.php?action=message-accounts    Admins: student accounts (used through the Teacher MCP), unread counts
 * POST api.php?action=message-account     Admins: { studentId, remove? } give a student an account, or take it away
 * GET  api.php?action=message-recipients   Staff and departments to write to
 * GET  api.php?action=message-unread       { unread, interventions } (unread intervention log notes)
 *
 * Teachers and admins, student interventions (Interventions.fnc.php; teachers: those whose team they are on):
 * GET  api.php?action=interventions[&status=open|closed|all][&q=TEXT]
 * POST api.php?action=intervention-create   { studentId, startDate, caseManagerId }   Admins
 * GET  api.php?action=intervention&id=ID
 * GET  api.php?action=intervention-grades&id=ID[&mp=ID]
 * GET  api.php?action=intervention-course&id=ID&cp=ID[&mp=ID]
 * POST api.php?action=intervention-note     { id, body }
 * POST api.php?action=intervention-accommodation { id, body } or { id, accommodationId, remove }
 * POST api.php?action=intervention-update   { id, addStaffId?, removeStaffId?, caseManagerId?, startDate?, status? }   Admins
 *
 * Admins, staff departments (shown in Section Planning and the Master Schedule):
 * GET  api.php?action=departments
 * POST api.php?action=department-save   { id?, parentId?, title }   Create or rename
 * POST api.php?action=department-delete { id }
 * POST api.php?action=department-member { departmentId, staffId, member, lead }
 * GET  api.php?action=department-copy   Copy from last year: who would be added
 * POST api.php?action=department-copy-apply   Add them, clear members with no account this year
 *
 * Until the first login step is done (session.firstLogin), every action but
 * session and first-login answers 403 first_login_required.
 *
 * Writes (POST) must send the X-CSRF-Token header returned by action=session.
 *
 * @package Next plugin
 */

// Never let a PHP notice corrupt the JSON response.
ini_set( 'display_errors', '0' );

require_once __DIR__ . '/includes/Api.fnc.php';
require_once __DIR__ . '/includes/Sports.fnc.php';
require_once __DIR__ . '/includes/Departments.fnc.php';

/**
 * No RosarioSIS session cookie: answer before session_start().
 * Starting a session here would set a second "RosarioSIS" cookie scoped to
 * /plugins/Next/, which the browser would then send ahead of the real one
 * and the user would look logged out to this API even after logging in.
 */
if ( empty( $_COOKIE['RosarioSIS'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

// RosarioSIS includes files relative to its root.
chdir( __DIR__ . '/../..' );

// Warehouse.php may print HTML (database error, CSRF message): capture it.
ob_start();

require_once 'Warehouse.php';

$boot_output = ob_get_clean();

if ( $boot_output !== '' && trim( $boot_output ) !== '' )
{
	error_log( 'Next API: Warehouse output: ' . mb_substr( strip_tags( $boot_output ), 0, 500 ) );

	NextApiSend( 500, [ 'error' => 'boot_failed' ] );
}

// From here on, capture stray output and answer JSON even if RosarioSIS exits.
register_shutdown_function( 'NextApiShutdown' );

ob_start();

global $RosarioPlugins;

if ( empty( $RosarioPlugins['Next'] ) )
{
	// Plugin not activated in School > Configuration > Plugins.
	NextApiSend( 404, [ 'error' => 'plugin_inactive' ] );
}

if ( empty( $_SESSION['STAFF_ID'] ) )
{
	NextApiSend( 401, [ 'error' => 'not_logged_in' ] );
}

// Teacher Next and Admin Next. Students and parents: not yet.
if ( ! in_array( User( 'PROFILE' ), [ 'teacher', 'admin' ], true ) )
{
	NextApiSend( 403, [ 'error' => 'profile_not_supported' ] );
}

NextApiEnsureContext();

$method = $_SERVER['REQUEST_METHOD'];

if ( $method !== 'GET' )
{
	NextApiCheckCsrf();
}

// Keep the session open, even for reads: SimDate() (DBDate()) falls back to the
// real date once the session is closed. Requests of one user therefore run one
// at a time (PHP session lock).

$action = isset( $_GET['action'] ) ? (string) $_GET['action'] : '';

require_once __DIR__ . '/includes/FirstLogin.fnc.php';

// Admin actions; every other action except session and first-login is for teachers.
$admin_actions = [ 'master-schedule', 'master-section', 'students', 'student-profile', 'student-grades', 'student-course', 'on-track',
	'plans', 'plan-create', 'plan-rename', 'plan-delete', 'plan', 'plan-lock', 'plan-heartbeat', 'plan-unlock', 'plan-sections',
	'plan-preview', 'plan-load', 'teacher-rules', 'section-options', 'section-create',
	'grad-setup', 'grad-lists', 'grad-courses', 'grad-plan', 'grad-plan-delete', 'grad-students', 'grad-assign', 'grad-audit', 'grad-report',
	'departments', 'department-save', 'department-delete', 'department-member', 'department-copy', 'department-copy-apply',
	'quick-swap-student', 'quick-swap-options', 'quick-swap', 'board', 'board-move', 'roll-users', 'roll-users-apply' ];

// Actions for teachers and administrators alike.
$both_actions = [ 'student', 'message-students', 'message-student-teachers', 'messages', 'message-thread', 'message-send', 'message-archive', 'message-star', 'message-recipients', 'message-unread', 'message-accounts', 'message-account',
	'interventions', 'intervention-create', 'intervention', 'intervention-grades', 'intervention-course', 'intervention-note',
	'intervention-accommodation', 'intervention-update' ];

if ( $action !== 'session'
	&& $action !== 'first-login' )
{
	if ( NextFirstLoginPending() )
	{
		NextApiSend( 403, [ 'error' => 'first_login_required' ] );
	}

	$wanted = in_array( $action, $admin_actions, true ) ? 'admin' : 'teacher';

	// Teachers and administrators.
	if ( $action !== 'context'
		&& User( 'PROFILE' ) !== $wanted
		&& ! ( in_array( $action, $both_actions, true )
			&& in_array( User( 'PROFILE' ), [ 'admin', 'teacher' ], true ) ) )
	{
		NextApiSend( 403, [ 'error' => $wanted === 'admin' ? 'admins_only' : 'teachers_only' ] );
	}
}

switch ( $method . ' ' . $action )
{
	case 'GET session':

		NextApiSend( 200, NextApiSession() );

	case 'POST context':

		require_once __DIR__ . '/includes/Section.fnc.php';

		NextApiSend( 200, NextApiSwitchYear( NextApiJsonBody() ) );

	case 'POST first-login':

		require_once __DIR__ . '/includes/Section.fnc.php';

		NextApiSend( 200, NextFirstLoginSave( NextApiJsonBody() ) );

	case 'GET teaching-center':

		require_once __DIR__ . '/includes/TeachingCenter.fnc.php';

		$date = NextApiDateParam( 'date' );

		NextApiSend( 200, NextTeachingCenter( $date ) );

	case 'GET sections':

		require_once __DIR__ . '/includes/TeachingCenter.fnc.php';

		NextApiSend( 200, [ 'sections' => NextSections() ] );

	case 'GET attendance':

		require_once __DIR__ . '/includes/TeachingCenter.fnc.php';
		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Attendance.fnc.php';

		NextApiSend( 200, NextAttendance(
			NextApiIntParam( 'cp' ),
			NextApiDateParam( 'date' ),
			NextApiIntParam( 'period' ),
			NextApiIntParam( 'category' )
		) );

	case 'POST attendance':

		require_once __DIR__ . '/includes/TeachingCenter.fnc.php';
		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Attendance.fnc.php';

		NextApiSend( 200, NextAttendanceSave( NextApiJsonBody() ) );

	case 'GET gradebook':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';

		NextApiSend( 200, NextGradebook( NextApiIntParam( 'cp' ), NextApiIntParam( 'mp' ) ) );

	case 'POST gradebook':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';

		NextApiSend( 200, NextGradebookSave( NextApiJsonBody() ) );

	case 'GET assignment':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/Assignments.fnc.php';

		NextApiSend( 200, NextAssignment(
			NextApiIntParam( 'cp' ),
			NextApiIntParam( 'mp' ),
			NextApiIntParam( 'id' )
		) );

	case 'POST assignment':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/Assignments.fnc.php';

		NextApiSend( 200, NextAssignmentSave( NextApiJsonBody() ) );

	case 'POST assignment-delete':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/Assignments.fnc.php';

		NextApiSend( 200, NextAssignmentDelete( NextApiJsonBody() ) );

	case 'POST assignment-type':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AssignmentTypes.fnc.php';

		NextApiSend( 200, NextAssignmentTypeSave( NextApiJsonBody() ) );

	case 'POST assignment-type-delete':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AssignmentTypes.fnc.php';

		NextApiSend( 200, NextAssignmentTypeDelete( NextApiJsonBody() ) );

	case 'POST gradebook-weight':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AssignmentTypes.fnc.php';

		NextApiSend( 200, NextGradebookWeightSave( NextApiJsonBody() ) );

	case 'GET final-grades':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/FinalGrades.fnc.php';

		NextApiSend( 200, NextFinalGrades( NextApiIntParam( 'cp' ), NextApiIntParam( 'mp' ) ) );

	case 'POST final-grades':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/FinalGrades.fnc.php';

		NextApiSend( 200, NextFinalGradesSave( NextApiJsonBody() ) );

	case 'GET message-students':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Student.fnc.php';

		$visible = AllowUse( 'Students/Student.php' ) ?
			NextStudentsVisible( explode( ',', substr( (string) issetVal( $_GET['ids'], '' ), 0, 2400 ) ) ) :
			[];

		$students = [];

		foreach ( $visible as $id => $name )
		{
			$students[] = [ 'studentId' => $id, 'name' => $name ];
		}

		NextApiSend( 200, [ 'students' => $students ] );

	case 'GET student':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Student.fnc.php';

		NextApiSend( 200, NextStudent( NextApiIntParam( 'id' ), NextApiIntParam( 'cp' ) ) );

	case 'GET roster':

		require_once __DIR__ . '/includes/Section.fnc.php';

		$section = NextApiSection( NextApiIntParam( 'cp' ) );

		NextApiSend( 200, [
			'section' => NextApiSectionPayload( $section ),
			'date' => DBDate(),
			'students' => array_values( array_map( function( $s )
			{
				return [
					'studentId' => (int) $s['STUDENT_ID'],
					'name' => $s['FULL_NAME'],
					'grade' => $s['GRADE_SHORT'],
				];
			}, (array) NextApiRoster( DBDate() ) ) ),
		] );

	case 'GET master-schedule':

		require_once __DIR__ . '/includes/MasterSchedule.fnc.php';

		NextApiSend( 200, NextMasterSchedule( NextApiIntParam( 'mp' ) ) );

	case 'GET master-section':

		require_once __DIR__ . '/includes/MasterSchedule.fnc.php';

		NextApiSend( 200, NextMasterSection( NextApiIntParam( 'cp' ), NextApiIntParam( 'mp' ) ) );

	case 'GET students':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';

		NextApiSend( 200, NextAdminStudentSearch(
			isset( $_GET['q'] ) && is_string( $_GET['q'] ) ? $_GET['q'] : '',
			NextApiIntParam( 'grade' ),
			! empty( $_GET['inactive'] )
		) );

	case 'GET student-profile':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';

		NextApiSend( 200, NextAdminStudent( NextApiIntParam( 'id' ) ) );

	case 'GET student-grades':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';

		NextApiSend( 200, NextAdminStudentGrades( NextApiIntParam( 'id' ), NextApiIntParam( 'mp' ) ) );

	case 'GET student-course':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';

		NextApiSend( 200, NextAdminStudentCourse(
			NextApiIntParam( 'id' ),
			NextApiIntParam( 'cp' ),
			NextApiIntParam( 'mp' )
		) );

	case 'GET quick-swap-student':
	case 'GET quick-swap-options':
	case 'POST quick-swap':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';
		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/QuickSwap.fnc.php';

		if ( $method === 'POST' )
		{
			NextApiSend( 200, NextQuickSwap( NextApiJsonBody() ) );
		}

		if ( $action === 'quick-swap-student' )
		{
			NextApiSend( 200, NextQuickSwapStudent( NextApiIntParam( 'id' ) ) );
		}

		NextApiSend( 200, NextQuickSwapOptions(
			NextApiIntParam( 'student' ),
			NextApiIntParam( 'cp' ),
			NextApiIntParam( 'period' ),
			NextApiDateParam( 'date' )
		) );

	case 'GET roll-users':
	case 'POST roll-users-apply':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/RollUsers.fnc.php';

		NextApiSend( 200, $method === 'POST' ? NextRollUsersApply( NextApiJsonBody() ) : NextRollUsers() );

	case 'GET board':
	case 'POST board-move':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';
		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/QuickSwap.fnc.php';
		require_once __DIR__ . '/includes/Board.fnc.php';

		if ( $method === 'POST' )
		{
			NextApiSend( 200, NextBoardMove( NextApiJsonBody() ) );
		}

		NextApiSend( 200, NextBoard( NextApiIntParam( 'period' ), (string) issetVal( $_GET['date'], '' ) ) );

	case 'GET on-track':

		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/OnTrack.fnc.php';

		NextApiSend( 200, NextOnTrack( NextApiIntParam( 'grade' ), NextApiIntParam( 'mp' ) ) );

	case 'GET plans':
	case 'POST plan-create':
	case 'POST plan-rename':
	case 'POST plan-delete':
	case 'GET plan':
	case 'POST plan-lock':
	case 'POST plan-heartbeat':
	case 'POST plan-unlock':
	case 'POST plan-sections':
	case 'GET plan-preview':
	case 'POST plan-load':
	case 'GET teacher-rules':
	case 'POST teacher-rules':
	case 'GET section-options':
	case 'POST section-create':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/MasterSchedule.fnc.php';
		require_once __DIR__ . '/includes/Planning.fnc.php';

		$token = isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? $_GET['token'] : '';

		switch ( $method . ' ' . $action )
		{
			case 'GET plans': NextApiSend( 200, NextPlans() );
			case 'POST plan-create': NextApiSend( 200, NextPlanCreate( NextApiJsonBody() ) );
			case 'POST plan-rename': NextApiSend( 200, NextPlanRename( NextApiJsonBody() ) );
			case 'POST plan-delete': NextApiSend( 200, NextPlanDelete( NextApiJsonBody() ) );
			case 'GET plan': NextApiSend( 200, NextPlan( NextApiIntParam( 'id' ), $token ) );
			case 'POST plan-lock': NextApiSend( 200, NextPlanLock( NextApiJsonBody() ) );
			case 'POST plan-heartbeat': NextApiSend( 200, NextPlanHeartbeat( NextApiJsonBody() ) );
			case 'POST plan-unlock': NextApiSend( 200, NextPlanUnlock( NextApiJsonBody() ) );
			case 'POST plan-sections': NextApiSend( 200, NextPlanSectionsApply( NextApiJsonBody() ) );
			case 'GET plan-preview': NextApiSend( 200, NextPlanLoadPreview( NextApiIntParam( 'id' ), $token ) );
			case 'POST plan-load': NextApiSend( 200, NextPlanLoad( NextApiJsonBody() ) );
			case 'GET teacher-rules': NextApiSend( 200, NextTeacherRulesPage() );
			case 'POST teacher-rules': NextApiSend( 200, NextTeacherRulesSave( NextApiJsonBody() ) );
			case 'GET section-options': NextApiSend( 200, NextSectionOptions() );
			case 'POST section-create': NextApiSend( 200, NextSectionCreate( NextApiJsonBody() ) );
		}

	case 'GET messages':
	case 'GET message-thread':
	case 'POST message-send':
	case 'POST message-archive':
	case 'POST message-star':
	case 'GET message-student-teachers':
	case 'GET message-recipients':
	case 'GET message-unread':
	case 'GET message-accounts':
	case 'POST message-account':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Messaging.fnc.php';

		switch ( $method . ' ' . $action )
		{
			case 'GET messages':
				NextApiSend( 200, NextMsgThreads(
					isset( $_GET['box'] ) && in_array( $_GET['box'], [ 'inbox', 'starred', 'sent', 'archived', 'all' ], true ) ? $_GET['box'] : 'inbox',
					isset( $_GET['q'] ) && is_string( $_GET['q'] ) ? $_GET['q'] : '',
					! empty( $_GET['unread'] )
				) );
			case 'GET message-thread': NextApiSend( 200, NextMsgThread( NextApiIntParam( 'id' ) ) );
			case 'POST message-send': NextApiSend( 200, NextMsgSend( NextApiJsonBody() ) );
			case 'POST message-archive': NextApiSend( 200, NextMsgArchive( NextApiJsonBody() ) );
			case 'POST message-star': NextApiSend( 200, NextMsgStar( NextApiJsonBody() ) );
			case 'GET message-student-teachers': NextApiSend( 200, NextMsgStudentTeachers( NextApiIntParam( 'id' ) ) );
			case 'GET message-recipients': NextApiSend( 200, NextMsgRecipients() );
			case 'GET message-accounts': NextApiSend( 200, NextMsgStudentAccounts() );
			case 'POST message-account': NextApiSend( 200, NextMsgStudentAccountSave( NextApiJsonBody() ) );
			case 'GET message-unread':

				// The menu's badges: messages and intervention log notes.
				require_once __DIR__ . '/includes/Student.fnc.php';
				require_once __DIR__ . '/includes/Gradebook.fnc.php';
				require_once __DIR__ . '/includes/AdminStudents.fnc.php';
				require_once __DIR__ . '/includes/Interventions.fnc.php';

				NextApiSend( 200, [ 'unread' => NextMsgUnreadCount(), 'interventions' => NextInterventionUnread() ] );
		}

	case 'GET interventions':
	case 'POST intervention-create':
	case 'GET intervention':
	case 'GET intervention-grades':
	case 'GET intervention-course':
	case 'POST intervention-note':
	case 'POST intervention-accommodation':
	case 'POST intervention-update':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Student.fnc.php';
		require_once __DIR__ . '/includes/Gradebook.fnc.php';
		require_once __DIR__ . '/includes/AdminStudents.fnc.php';
		require_once __DIR__ . '/includes/Interventions.fnc.php';

		switch ( $method . ' ' . $action )
		{
			case 'GET interventions':
				NextApiSend( 200, NextInterventions(
					isset( $_GET['status'] ) && in_array( $_GET['status'], [ 'open', 'closed', 'all' ], true ) ? $_GET['status'] : 'open',
					isset( $_GET['q'] ) && is_string( $_GET['q'] ) ? $_GET['q'] : ''
				) );
			case 'POST intervention-create': NextApiSend( 200, NextInterventionCreate( NextApiJsonBody() ) );
			case 'GET intervention': NextApiSend( 200, NextIntervention( NextApiIntParam( 'id' ), true ) );
			case 'GET intervention-grades': NextApiSend( 200, NextInterventionGrades( NextApiIntParam( 'id' ), NextApiIntParam( 'mp' ) ) );
			case 'GET intervention-course':
				NextApiSend( 200, NextInterventionCourse( NextApiIntParam( 'id' ), NextApiIntParam( 'cp' ), NextApiIntParam( 'mp' ) ) );
			case 'POST intervention-note': NextApiSend( 200, NextInterventionNote( NextApiJsonBody() ) );
			case 'POST intervention-accommodation': NextApiSend( 200, NextInterventionAccommodation( NextApiJsonBody() ) );
			case 'POST intervention-update': NextApiSend( 200, NextInterventionUpdate( NextApiJsonBody() ) );
		}

	case 'GET departments':
	case 'POST department-save':
	case 'POST department-delete':
	case 'POST department-member':
	case 'GET department-copy':
	case 'POST department-copy-apply':

		require_once __DIR__ . '/includes/Section.fnc.php';

		switch ( $method . ' ' . $action )
		{
			case 'GET departments': NextApiSend( 200, NextDepartmentsPage() );
			case 'POST department-save': NextApiSend( 200, NextDepartmentSave( NextApiJsonBody() ) );
			case 'POST department-delete': NextApiSend( 200, NextDepartmentDelete( NextApiJsonBody() ) );
			case 'POST department-member': NextApiSend( 200, NextDepartmentMember( NextApiJsonBody() ) );
			case 'GET department-copy': NextApiSend( 200, NextDeptCopyPreview() );
			case 'POST department-copy-apply': NextApiSend( 200, NextDeptCopyApply() );
		}

	case 'GET grad-setup':
	case 'POST grad-lists':
	case 'POST grad-courses':
	case 'GET grad-plan':
	case 'POST grad-plan':
	case 'POST grad-plan-delete':
	case 'GET grad-students':
	case 'POST grad-assign':
	case 'GET grad-audit':
	case 'GET grad-report':

		require_once __DIR__ . '/includes/Section.fnc.php';
		require_once __DIR__ . '/includes/Graduation.fnc.php';

		switch ( $method . ' ' . $action )
		{
			case 'GET grad-setup': NextApiSend( 200, NextGradSetup() );
			case 'POST grad-lists': NextApiSend( 200, NextGradListsSave( NextApiJsonBody() ) );
			case 'POST grad-courses': NextApiSend( 200, NextGradCoursesSave( NextApiJsonBody() ) );
			case 'GET grad-plan': NextApiSend( 200, NextGradPlanGet( NextApiIntParam( 'id' ) ) );
			case 'POST grad-plan': NextApiSend( 200, NextGradPlanSave( NextApiJsonBody() ) );
			case 'POST grad-plan-delete': NextApiSend( 200, NextGradPlanDelete( NextApiJsonBody() ) );
			case 'GET grad-students':
				NextApiSend( 200, NextGradStudents(
					NextApiIntParam( 'grade' ),
					isset( $_GET['plan'] ) && $_GET['plan'] === '-1' ? -1 : NextApiIntParam( 'plan' ),
					isset( $_GET['q'] ) && is_string( $_GET['q'] ) ? $_GET['q'] : ''
				) );
			case 'POST grad-assign': NextApiSend( 200, NextGradAssign( NextApiJsonBody() ) );
			case 'GET grad-audit': NextApiSend( 200, NextGradAudit( NextApiIntParam( 'id' ), NextApiIntParam( 'plan' ) ) );
			case 'GET grad-report':
				require_once __DIR__ . '/includes/GraduationReport.fnc.php';
				NextApiSend( 200, NextGradReport( NextApiIntParam( 'grade' ) ) );
		}

	default:

		NextApiSend( 404, [ 'error' => 'unknown_action' ] );
}
