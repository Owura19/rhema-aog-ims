<?php

namespace App\Http\Controllers;

use App\Models\SmsLog;
use App\Services\Sms\SmsTemplates;
use Illuminate\Http\Request;

/** Super Admin only (routes/web.php): a read-only list of church texts. */
class SmsLogController extends Controller
{
    public function index(Request $request, SmsTemplates $templates)
    {
        $types = $templates->types();
        $status = in_array($request->query('status'), SmsLog::STATUSES, true) ? $request->query('status') : null;
        $type = in_array($request->query('type'), $types, true) ? $request->query('type') : null;

        $logs = SmsLog::query()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return view('sms-log.index', [
            'logs'     => $logs,
            'types'    => $types,
            'statuses' => SmsLog::STATUSES,
            'status'   => $status,
            'type'     => $type,
        ]);
    }
}
