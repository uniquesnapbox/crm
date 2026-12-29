<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Models\CustomLinkSetting;
use App\Models\EmployeeActivity;
use App\Models\GlobalSetting;
use Carbon\Carbon;
use App\Models\UserChat;
use App\Models\TaskHistory;
use App\Models\UserActivity;
use App\Models\ProjectTimeLog;
use App\Models\ProjectActivity;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use App\Traits\UniversalSearchTrait;
use Illuminate\Support\Facades\Route;

class AccountBaseController extends Controller
{

    use  UniversalSearchTrait;

    /**
     * UserBaseController constructor.
     */
    public function __construct()
    {
        parent::__construct();

        if (!(app()->runningInConsole() || config('app.seeding'))) {
            $this->currentRouteName = request()->route()->getName();
        }

        $this->middleware(function ($request, $next) {

            // Keep this function at top
            $this->adminSpecific();

            // Call this function after adminSpecific
            $this->common();

            return $next($request);
        });
    }

    public function adminSpecific()
    {
        $user = user();
        
        // Skip if user is not authenticated
        if (!$user) {
            return;
        }

        abort_403(!$user->admin_approval && request()->ajax());

        if (!$user->admin_approval && Route::currentRouteName() != 'account_unverified') {
            // send() is added to force redirect from here rather return to called function
            return redirect(route('account_unverified'))->send();
        }

        $this->adminTheme = admin_theme();
        $this->invoiceSetting = invoice_setting();

        $this->modules = user_modules();

        if ((in_array('messages', user_modules()))) {
            $this->unreadMessagesCount = UserChat::where('to', user()->id)
                ->where('message_seen', 'no')
                ->count();
        }

        $this->viewTimelogPermission = user()->permission('view_timelogs');

        $activeTimerCacheKey = 'active_timer_count_' . company()->id . '_' . user()->id . '_' . $this->viewTimelogPermission . '_' . manage_active_timelogs();
        $this->activeTimerCount = Cache::remember($activeTimerCacheKey, now()->addSeconds(5), function () {
            $query = ProjectTimeLog::whereNull('end_time')
                ->doesntHave('activeBreak')
                ->join('users', 'users.id', 'project_time_logs.user_id')
                ->select('project_time_logs.id');

            if ($this->viewTimelogPermission != 'all' && manage_active_timelogs() != 'all') {
                $query->where('project_time_logs.user_id', user()->id);
            }

            return $query->count();
        });

        $this->selfActiveTimer = ProjectTimeLog::selfActiveTimer();

        $this->customLink = custom_link_setting();
    }

    public function common()
    {
        $user = user();

        // Guard against null user during account bootstrapping.
        if (!$user) {
            return;
        }

        $this->fields = [];
        $this->languageSettings = language_setting();
        $this->pushSetting = push_setting();
        $this->smtpSetting = smtp_setting();
        $this->pusherSettings = pusher_settings();

        $this->company = company();
        $locale = $user->locale ?: config('app.locale');
        $companyLocale = $this->company ? ($this->company->locale ?: $locale) : $locale;

        App::setLocale($locale);
        Carbon::setLocale($locale);
        setlocale(LC_TIME, $locale . '_' . mb_strtoupper($companyLocale));

        $this->user = $user;
        $this->unreadNotificationCount = Cache::remember(
            'unread_notification_count_' . $this->user->id,
            now()->addSeconds(5),
            fn () => $this->user->unreadNotifications()->count()
        );
        $this->stickyNotes = Cache::remember(
            'sticky_notes_' . $this->user->id,
            now()->addSeconds(15),
            fn () => $this->user->sticky
        );

        $this->worksuitePlugins = worksuite_plugins();

        $this->checkListTotal = GlobalSetting::CHECKLIST_TOTAL;

        if (in_array('admin', user_roles())) {
            $this->appTheme = admin_theme();
            $this->checkListCompleted = GlobalSetting::checkListCompleted();
        }
        else if (in_array('client', user_roles())) {
            $this->appTheme = client_theme();
        }
        else {
            $this->appTheme = employee_theme();
        }

        $this->sidebarUserPermissions = sidebar_user_perms();
    }

    public function logProjectActivity($projectId, $text)
    {
        $activity = new ProjectActivity();
        $activity->project_id = $projectId;
        $activity->activity = $text;
        $activity->save();
    }

    public function logUserActivity($userId, $text)
    {
        $activity = new UserActivity();
        $activity->user_id = $userId;
        $activity->activity = $text;
        $activity->save();
    }

    public function logTaskActivity($taskID, $userID, $text, $boardColumnId = null, $subTaskId = null)
    {
        $activity = new TaskHistory();
        $activity->task_id = $taskID;

        if (!is_null($subTaskId)) {
            $activity->sub_task_id = $subTaskId;
        }

        $activity->user_id = $userID;
        $activity->details = $text;

        if (!is_null($boardColumnId)) {
            $activity->board_column_id = $boardColumnId;
        }

        $activity->save();
    }

}
