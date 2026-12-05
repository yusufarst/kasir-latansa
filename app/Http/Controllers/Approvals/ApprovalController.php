<?php

namespace App\Http\Controllers\Approvals;

use App\Support\Approvals\Approvals;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * approvals.store (SCR-APPROVAL, APPR-SUBMIT, C-17): the JSON command of the approval dialog. The
 * token it returns is passed with the requested action, which consumes it in its own commit.
 */
class ApprovalController
{
    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $digits = (int) Permissions::contract()['approvals']['pin']['digits'];

        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'action' => ['required', 'string', Rule::in(array_keys(Permissions::contract()['approvals']['actions']))],
            'binds' => ['present', 'array'],
            'approver_id' => ['required', 'integer', 'min:1'],
            'pin' => ['required', 'string', "regex:/^\\d{{$digits}}$/"],
        ], [
            'approver_id.required' => 'Pilih penyetuju.',
            'pin.*' => "PIN harus {$digits} angka.",
        ]);

        $result = Approvals::grant($request->user(), $outlet, $input['action'], $input['binds'], (int) $input['approver_id'], $input['pin'], $input['client_uuid']);

        return response()->json($result);
    }
}
