<?php

namespace App\Http\Controllers;

use App\Facades\LibrenmsConfig;
use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\Eventlog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\Severity;

class AlertController extends Controller
{
    public function showNote(AlertFault $fault): JsonResponse
    {
        $alert = Alert::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->first();
        abort_unless($alert !== null, 403, __('You are not authorised to access this alert'));
        $this->authorize('view', $alert);

        return response()->json([
            'status' => 'ok',
            'message' => __('Alert note retrieved'),
            'note' => (string) $fault->note,
        ]);
    }

    public function updateNote(Request $request, AlertFault $fault): JsonResponse
    {
        $alert = Alert::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->first();
        abort_unless($alert !== null, 403, __('You are not authorised to access this alert'));
        $this->authorize('update', $alert);

        $validated = $request->validate(['note' => 'nullable|string']);
        $note = strip_tags($validated['note'] ?? '');

        $rule = $fault->rule;
        $targets = AlertFault::query();
        if ($rule !== null && AlertUtil::shouldNotifyPerEntity($rule, AlertUtil::openEntityCountForRuleDevice($rule->id, $fault->device_id))) {
            $targets->whereKey($fault->id);
        } else {
            $targets->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->open();
        }

        // The database may report zero changed rows when the target notes already match.
        abort_if($targets->update(['note' => $note]) === 0 && ! $targets->exists(), 409, __('Could not update note'));

        return response()->json([
            'status' => 'ok',
            'message' => __('Note updated'),
            'note' => $note,
        ]);
    }

    public function ack(Request $request, AlertFault $fault): JsonResponse
    {
        // the rule-level alert may be gone (stale rule), so authorize against the fault's device regardless
        $this->authorize('update', Alert::query()->firstOrNew(['rule_id' => $fault->rule_id, 'device_id' => $fault->device_id]));

        $this->validate($request, [
            'state' => 'required|int',
            'ack_msg' => 'nullable|string',
            'ack_until_clear' => 'nullable|in:0,1,true,false',
        ]);

        $state = $request->input('state');
        $state_description = '';
        $newState = null;
        if ($state == AlertState::ACKNOWLEDGED) {
            $newState = AlertState::ACTIVE;
            $state_description = 'UnAck';
        } elseif ($state >= AlertState::ACTIVE) {
            $newState = AlertState::ACKNOWLEDGED;
            $state_description = 'Ack';
        }

        if ($newState === null) {
            return response()->json([
                'message' => 'Fault has not been acknowledged.',
                'status' => 'error',
            ]);
        }

        $untilClear = filter_var($request->input('ack_until_clear'), FILTER_VALIDATE_BOOLEAN);
        $timestamp = date(LibrenmsConfig::get('dateformat.long'));
        $username = $request->user()->username;
        $ack_msg = $request->input('ack_msg');
        $note_suffix = "$timestamp - $state_description ($username) " . $ack_msg;

        $fault->loadMissing('rule');
        $rule = $fault->rule;
        $openCount = $rule !== null
            ? AlertUtil::openEntityCountForRuleDevice($rule->id, (int) $fault->device_id)
            : 1;
        $targets = ($rule !== null && AlertUtil::shouldNotifyPerEntity($rule, $openCount))
            ? collect([$fault])
            : AlertFault::query()->where('rule_id', $fault->rule_id)->where('device_id', $fault->device_id)->where('open', 1)->get();

        $saved = false;
        foreach ($targets as $target) {
            $target->state = $newState;
            $target->open = 1;
            $info = $target->info ?: [];
            $info['until_clear'] = $untilClear;
            $target->info = $info;
            $target->note = trim($target->note . PHP_EOL . $note_suffix);
            $saved = $target->save() || $saved;
        }

        if ($saved) {
            $fault->loadMissing('rule');
            if ($fault->rule) {
                new AlertRules($fault->device_id)->syncAlertState($fault->rule);
            }

            $rule_name = $fault->rule?->name;
            $act = strtolower($state_description) . 'nowledged';
            Eventlog::log("$username {$act} alert $rule_name note: $ack_msg", $fault->device_id, 'alert', Severity::Info, $fault->id);

            return response()->json([
                'message' => "Fault {$state_description}nowledged.",
                'status' => 'ok',
            ]);
        }

        return response()->json([
            'message' => 'Fault has not been acknowledged.',
            'status' => 'error',
        ]);
    }
}
