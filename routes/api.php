<?php

use App\Http\Controllers\Api\AcademicYearController;
use App\Http\Controllers\Api\AssistantAssignmentController;
use App\Http\Controllers\Api\AssistantClassroomController;
use App\Http\Controllers\Api\AttendanceCalendarExceptionController;
use App\Http\Controllers\Api\AttendanceClosureController;
use App\Http\Controllers\Api\AttendanceDayController;
use App\Http\Controllers\Api\AttendanceJustificationController;
use App\Http\Controllers\Api\AttendanceMarkController;
use App\Http\Controllers\Api\AttendanceScanController;
use App\Http\Controllers\Api\AttendanceScheduleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BulkEnrollmentController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CredentialPrintController;
use App\Http\Controllers\Api\EducationalLevelController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EmployeePositionController;
use App\Http\Controllers\Api\EnrollmentContinuityController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EnrollmentDraftController;
use App\Http\Controllers\Api\GradeController;
use App\Http\Controllers\Api\GradeSectionController;
use App\Http\Controllers\Api\GuardianController;
use App\Http\Controllers\Api\GuardianSessionController;
use App\Http\Controllers\Api\GuardianPushDeviceController;
use App\Http\Controllers\Api\GuardianStudentController;
use App\Http\Controllers\Api\InstitutionalUserController;
use App\Http\Controllers\Api\InstitutionLogoController;
use App\Http\Controllers\Api\InstitutionSettingController;
use App\Http\Controllers\Api\PositionController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\QrCardController;
use App\Http\Controllers\Api\SchoolImportController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentPhotoController;
use App\Http\Controllers\Api\StudentGuardianController;
use App\Http\Controllers\Api\RoleMatrixController;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile/auth')->controller(GuardianSessionController::class)->group(function () {
    Route::post('login', 'login')->middleware('throttle:30,1');
    Route::post('refresh', 'refresh')->middleware('throttle:120,1');
    Route::post('logout', 'logout')->middleware('throttle:120,1');
});

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login']);

    Route::middleware(['auth:api', 'account.active'])->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('refresh', [AuthController::class, 'refresh']);
    });
});

Route::middleware(['auth:api', 'account.active'])->group(function () {
    Route::put('guardian/push-device', [GuardianPushDeviceController::class, 'store']);
    Route::delete('guardian/push-device', [GuardianPushDeviceController::class, 'destroy']);
    Route::get('guardian/students/{student}/attendance/{period}/{date}', [GuardianStudentController::class, 'attendance'])
        ->whereNumber('student')->whereIn('period', ['day', 'week', 'month']);
    Route::get('guardian/students/notices/{before?}', [GuardianStudentController::class, 'notices'])
        ->whereNumber('before');
    Route::put('guardian/students/notices/{notice}/read', [GuardianStudentController::class, 'readNotice'])
        ->whereNumber('notice');
    Route::get('guardian/students', [GuardianStudentController::class, 'index']);
    Route::get('guardian/students/{student}', [GuardianStudentController::class, 'show'])
        ->whereNumber('student');

    Route::get('institution-settings', [InstitutionSettingController::class, 'show'])
        ->can('configuracion.ver');
    Route::put('institution-settings', [InstitutionSettingController::class, 'update'])
        ->can('configuracion.gestionar');
    Route::get('institution-settings/logo', [InstitutionLogoController::class, 'show'])
        ->can('configuracion.ver');
    Route::post('institution-settings/logo', [InstitutionLogoController::class, 'store'])
        ->can('configuracion.gestionar');
    Route::delete('institution-settings/logo', [InstitutionLogoController::class, 'destroy'])
        ->can('configuracion.gestionar');
    Route::prefix('catalogs')->middleware('can:catalogos.ver')->group(function () {
        Route::get(
            'guardian-relationships',
            [CatalogController::class, 'guardianRelationships']
        );
        Route::get(
            'enrollment-statuses',
            [CatalogController::class, 'enrollmentStatuses']
        );
        Route::get(
            'attendance-schedule-event-types',
            [CatalogController::class, 'attendanceScheduleEventTypes']
        );

        Route::get(
            'weekdays',
            [CatalogController::class, 'weekdays']
        );

        Route::get(
            'attendance-day-statuses',
            [CatalogController::class, 'attendanceDayStatuses',]
        );

        Route::get(
            'attendance-mark-statuses',
            [CatalogController::class, 'attendanceMarkStatuses',]
        );

        Route::get(
            'attendance-mark-sources',
            [CatalogController::class, 'attendanceMarkSources',]
        );

        Route::get(
            'attendance-justification-statuses',
            [CatalogController::class, 'attendanceJustificationStatuses',]
        );

        Route::get(
            'attendance-calendar-exception-types',
            [CatalogController::class, 'attendanceCalendarExceptionTypes',]
        );

        Route::get(
            'attendance-schedule-types',
            [CatalogController::class, 'attendanceScheduleTypes',]
        );
    });

    Route::apiResource('academic-years', AcademicYearController::class)
        ->only(['index', 'show'])->middleware('can:configuracion.ver');
    Route::apiResource('academic-years', AcademicYearController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:configuracion.gestionar');

    Route::apiResource('educational-levels', EducationalLevelController::class)
        ->only(['index', 'show'])->middleware('can:configuracion.ver');
    Route::apiResource('educational-levels', EducationalLevelController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:configuracion.gestionar');

    Route::apiResource('grades', GradeController::class)
        ->only(['index', 'show'])->middleware('can:configuracion.ver');
    Route::apiResource('grades', GradeController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:configuracion.gestionar');

    Route::apiResource('sections', SectionController::class)
        ->only(['index', 'show'])->middleware('can:configuracion.ver');
    Route::apiResource('sections', SectionController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:configuracion.gestionar');

    Route::apiResource('grade-sections', GradeSectionController::class)
        ->only(['index', 'show'])->middleware('can:aulas.ver');
    Route::apiResource('grade-sections', GradeSectionController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:aulas.gestionar');

    Route::apiResource('positions', PositionController::class)
        ->only(['index', 'show'])->middleware('can:personal.ver');
    Route::apiResource('positions', PositionController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:personal.gestionar');

    Route::apiResource('persons', PersonController::class)
        ->only(['index', 'show'])->middleware('can:personas.buscar');
    Route::apiResource('persons', PersonController::class)
        ->only(['store', 'update', 'destroy'])->middleware('can:personas.gestionar');

    Route::apiResource('students', StudentController::class)
        ->only(['index', 'show'])->middleware('can:estudiantes.ver');
    Route::apiResource('students', StudentController::class)
        ->only(['store'])->middleware('can:estudiantes.crear');

    Route::apiResource('students', StudentController::class)
        ->only(['update'])->middleware('can:estudiantes.editar');
    Route::apiResource('students', StudentController::class)
        ->only(['destroy'])->middleware('can:estudiantes.eliminar');

    Route::apiResource('guardians', GuardianController::class)
        ->only(['show'])->middleware('can:apoderados.ver');
    Route::apiResource('guardians', GuardianController::class)
        ->only(['store', 'update'])->middleware('can:apoderados.gestionar');

    Route::post('attendance/kiosk-photo', [StudentPhotoController::class, 'kiosk'])
        ->can('estudiantes.ver');

    Route::prefix('students/{student}')->group(function () {
        Route::middleware('can:estudiantes.ver')->group(function () {
            Route::get('photo', [StudentPhotoController::class, 'show']);
            Route::get('photo/thumbnail', [StudentPhotoController::class, 'thumbnail']);
            Route::post('photo', [StudentPhotoController::class, 'store'])->can('estudiantes.editar');
            Route::delete('photo', [StudentPhotoController::class, 'destroy'])->can('estudiantes.editar');
        });
        Route::get('guardians', [StudentGuardianController::class, 'index'])->can('apoderados.ver');
        Route::middleware('can:apoderados.gestionar')->group(function () {
            Route::post('guardians', [StudentGuardianController::class, 'store']);
            Route::patch('guardians/{studentGuardian}', [StudentGuardianController::class, 'update']);
            Route::delete('guardians/{studentGuardian}', [StudentGuardianController::class, 'destroy']);
        });
        Route::get('enrollments', [EnrollmentController::class, 'studentHistory'])->can('matriculas.ver');
        Route::get('qr-card', [QrCardController::class, 'current'])->can('credenciales.ver');
        Route::patch('qr-card/status', [QrCardController::class, 'updateStatus'])->can('credenciales.estado');
    });
    Route::get('credential-print/students', [CredentialPrintController::class, 'index'])
        ->can('credenciales.imprimir');

    Route::apiResource('employees', EmployeeController::class)
        ->only(['index', 'show'])->middleware('can:personal.ver');
    Route::apiResource('employees', EmployeeController::class)
        ->only(['store'])->middleware('can:personal.gestionar');

    Route::put('employees/{employee}/positions', [EmployeePositionController::class, 'update'])
        ->can('personal.gestionar');
    Route::patch('employees/{employee}/status', [EmployeeController::class, 'updateStatus'])
        ->can('personal.gestionar');

    Route::apiResource('assistant-assignments', AssistantAssignmentController::class)
        ->only(['index', 'show'])->middleware('can:asignaciones.ver');
    Route::apiResource('assistant-assignments', AssistantAssignmentController::class)
        ->only(['store'])->middleware('can:asignaciones.gestionar');

    Route::patch('assistant-assignments/{assistantAssignment}/finish', [AssistantAssignmentController::class, 'finish'])
        ->can('asignaciones.gestionar');
    Route::get('assistant/classrooms', [AssistantClassroomController::class, 'index'])
        ->can('asignaciones.propias');
    Route::get('assistant/classrooms/{classroom}/students', [AssistantClassroomController::class, 'students'])
        ->whereNumber('classroom')->can('asignaciones.propias');

    Route::prefix('school-imports')->middleware('can:importaciones.ver')->group(function () {
        Route::get('templates/{type}', [SchoolImportController::class, 'template']);
        Route::post('{type}', [SchoolImportController::class, 'store'])->middleware('throttle:10,1');
        Route::post('{key}/confirm-family', [SchoolImportController::class, 'confirmFamily'])->whereUuid('key');
        Route::post('{key}/confirm-enrollments', [SchoolImportController::class, 'confirmEnrollments'])->whereUuid('key');
        Route::get('{key}', [SchoolImportController::class, 'show'])->whereUuid('key');
    });

    Route::prefix('bulk-enrollments')
        ->middleware(['can:matriculas.ver', 'can:matriculas.gestionar', 'can:matriculas.masiva'])
        ->group(function () {
            Route::get('options', [BulkEnrollmentController::class, 'options']);
            Route::get('students', [BulkEnrollmentController::class, 'students']);
            Route::post('/', [BulkEnrollmentController::class, 'store']);
        });

    Route::prefix('enrollment-continuity')
        ->middleware(['can:matriculas.ver', 'can:matriculas.gestionar', 'can:matriculas.continuidad'])
        ->group(function () {
            Route::get('years', [EnrollmentContinuityController::class, 'years']);
            Route::get('classrooms', [EnrollmentContinuityController::class, 'classrooms']);
            Route::post('preview', [EnrollmentContinuityController::class, 'preview']);
            Route::get('drafts', [EnrollmentDraftController::class, 'index']);
            Route::post('drafts', [EnrollmentDraftController::class, 'store']);
            Route::get('drafts/{id}', [EnrollmentDraftController::class, 'show'])->whereNumber('id');
            Route::put('drafts/{id}', [EnrollmentDraftController::class, 'update'])->whereNumber('id');
            Route::delete('drafts/{id}', [EnrollmentDraftController::class, 'destroy'])->whereNumber('id');
            Route::post('drafts/{id}/confirm', [EnrollmentDraftController::class, 'confirm'])->whereNumber('id');
        });

    Route::apiResource('enrollments', EnrollmentController::class)
        ->only(['index', 'show'])->middleware('can:matriculas.ver');
    Route::apiResource('enrollments', EnrollmentController::class)
        ->only(['store', 'update'])->middleware('can:matriculas.gestionar');

    Route::apiResource('attendance-schedules', AttendanceScheduleController::class)
        ->only(['index', 'show'])->middleware('can:horarios.ver');
    Route::apiResource('attendance-schedules', AttendanceScheduleController::class)
        ->only(['store', 'update'])->middleware('can:horarios.gestionar');

    Route::apiResource('attendance-calendar-exceptions', AttendanceCalendarExceptionController::class)
        ->only(['index', 'show'])->middleware('can:horarios.ver');
    Route::apiResource('attendance-calendar-exceptions', AttendanceCalendarExceptionController::class)
        ->only(['store', 'update'])->middleware('can:horarios.gestionar');

    Route::post('attendance-calendar-exceptions/schedule-override', [AttendanceCalendarExceptionController::class, 'storeScheduleOverride'])
        ->can('horarios.gestionar');

    Route::get('attendance-reports/{report}/pdf', \App\Http\Controllers\Api\AttendanceExportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.exportar_pdf'])
        ->name('attendance.pdf');

    Route::get('attendance-reports/{report}/excel', \App\Http\Controllers\Api\AttendanceExportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.exportar_excel'])
        ->name('attendance.excel');

    Route::get('attendance-reports/risk', \App\Http\Controllers\Api\AttendanceRiskReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.riesgo']);

    Route::get('attendance-reports/statistics', \App\Http\Controllers\Api\AttendanceStatisticsReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.estadisticas']);

    Route::get('attendance-reports/justifications', \App\Http\Controllers\Api\AttendanceJustificationReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.justificaciones']);

    Route::get('attendance-reports/incidents', \App\Http\Controllers\Api\AttendanceIncidentReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.incidencias']);

    Route::get('attendance-reports/individual', \App\Http\Controllers\Api\AttendanceIndividualReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.individual']);

    Route::get('attendance-reports/monthly', \App\Http\Controllers\Api\AttendanceMonthlyReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.mensual']);

    Route::get('attendance-reports/daily', \App\Http\Controllers\Api\AttendanceDailyReportController::class)
        ->middleware(['can:reportes.ver', 'can:reportes.diario']);

    Route::get('attendance-reports/summary', \App\Http\Controllers\Api\AttendanceReportSummaryController::class)
        ->can('reportes.ver');

    Route::get('attendance-reports/access', \App\Http\Controllers\Api\AttendanceReportAccessController::class)
        ->can('reportes.ver');

    Route::prefix('attendance-closures')->middleware('can:cierres.ver')
        ->controller(AttendanceClosureController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('summary', \App\Http\Controllers\Api\AttendanceClosureSummaryController::class);
            Route::get('{run}', 'show')->whereNumber('run');
            Route::get('{run}/items', 'items')->whereNumber('run')->can('cierres.ver_errores');
            Route::match(['get', 'post'], '{run}/items/{item}/corrections', \App\Http\Controllers\Api\AttendanceCorrectionController::class)
                ->whereNumber(['run', 'item'])->middleware(['can:cierres.ver_errores', 'can:cierres.reprocesar', 'can:asistencia.ver']);
            Route::post('preview', 'preview')->can('cierres.simular');
            Route::post('/', 'store')->can('cierres.ejecutar');
        });

    Route::apiResource('attendance-days', AttendanceDayController::class)
        ->only(['index', 'show'])->middleware(\Spatie\Permission\Middleware\PermissionMiddleware::class.':asistencia.ver|asistencia.asignada,api');
    // El registro y las justificaciones se operan desde Mis aulas.
    Route::middleware([
        'can:asignaciones.propias',
        \Spatie\Permission\Middleware\PermissionMiddleware::class.':asistencia.ver|asistencia.asignada,api',
    ])->group(function () {
        Route::post('attendance-marks/manual', [AttendanceMarkController::class, 'storeManual'])
            ->can('asistencia.registrar_manual');
        Route::get('assistant/enrollments/{enrollment}/incidents', [AssistantClassroomController::class, 'incidents'])
            ->whereNumber('enrollment')->can('justificaciones.crear');

        Route::prefix('attendance-justifications')->group(function () {
            Route::get('/', [AttendanceJustificationController::class, 'index'])->can('justificaciones.ver');
            Route::post('/', [AttendanceJustificationController::class, 'store'])->can('justificaciones.crear');
            Route::get('{attendance_justification}', [AttendanceJustificationController::class, 'show'])
                ->can('justificaciones.ver');
            Route::get('{attendance_justification}/attachment', [AttendanceJustificationController::class, 'attachment'])
                ->can('justificaciones.ver');
        });
    });
    Route::patch('attendance-justifications/{attendance_justification}/review', [AttendanceJustificationController::class, 'review'])
        ->can('justificaciones.revisar');

    Route::get('role-matrix', [RoleMatrixController::class, 'index'])->can('roles.ver');
    Route::put('role-matrix/{name}', [RoleMatrixController::class, 'update'])
        ->can('roles.ver')->middleware('can:roles.gestionar');
    Route::get('roles', [InstitutionalUserController::class, 'roles'])->can('roles.ver');
    Route::prefix('institutional-users')->controller(InstitutionalUserController::class)->group(function () {
        Route::get('/', 'index')->can('usuarios.ver');
        Route::post('/', 'store')->can('usuarios.crear');
        Route::get('{user}', 'show')->can('usuarios.ver');
        Route::patch('{user}/status', 'status')->can('usuarios.estado');
        Route::patch('{user}/password', 'password')->can('usuarios.restablecer_clave');
        Route::put('{user}/roles', 'updateRoles')->can('usuarios.asignar_roles');
    });
});

// Ruta para escaneo de QR de asistencia
Route::post('attendance/scan', [AttendanceScanController::class, 'store',])
    ->middleware('throttle:attendance-scan');
