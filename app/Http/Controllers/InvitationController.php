<?php
namespace App\Http\Controllers;

use App\Models\{Invitation, Notification, Ledger, User};
use App\Services\ActivityLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvitationController extends Controller
{
    public function store(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $ledger = Ledger::whereKey($id)->lockForUpdate()->first();
            abort_unless($ledger, 404, '账本不存在');
            abort_unless($ledger->owner_id === auth()->id(), 403, '只有所有者可以邀请成员');
            abort_if($ledger->type === 'personal', 422, '个人账本不支持邀请成员，请使用团队账本');
            $data = $request->validate(['email' => 'required|email']);
            $user = User::where('email', $data['email'])->first();
            abort_unless($user, 422, '该邮箱尚未注册');
            abort_if($user->id === auth()->id() || $ledger->hasMember($user->id), 422, '该用户已经是账本成员');
            abort_if(Invitation::where('ledger_id', $ledger->id)->where('invitee_id', $user->id)->where('status', 'pending')->where('expires_at', '>', now())->exists(), 422, '已有待处理邀请');
            $invitation = Invitation::create(['ledger_id' => $ledger->id, 'inviter_id' => auth()->id(), 'invitee_id' => $user->id, 'status' => 'pending', 'expires_at' => now()->addDays(7)]);
            Notification::create([
                'user_id' => $user->id,
                'invitation_id' => $invitation->id,
                'type' => 'ledger_invitation',
                'status' => 'pending',
                'data' => [
                    'title' => auth()->user()->name . '邀请你加入「' . $ledger->name . '」',
                    'ledger_name' => $ledger->name,
                    'ledger_type' => $ledger->type,
                    'is_shared' => (bool) $ledger->is_shared,
                ],
            ]);
            ActivityLogService::record($ledger->id, 'member.invite', "向 {$user->email} 发送账本协作邀请", 'invitation', $invitation->id);
            return response()->json(['code' => 200, 'message' => '邀请已发送', 'data' => $invitation]);
        });
    }

    public function respond(Request $request, $id)
    {
        $data = $request->validate([
            'action' => 'required|in:accept,reject',
            'agree_sync' => 'sometimes|boolean',
        ]);
        return DB::transaction(function () use ($id, $data, $request) {
            // 与创建邀请、角色修改保持相同锁顺序：先账本再邀请。
            $candidate = Invitation::where('invitee_id', auth()->id())->findOrFail($id);
            $ledger = Ledger::whereKey($candidate->ledger_id)->lockForUpdate()->firstOrFail();
            $invitation = Invitation::where('invitee_id', auth()->id())->lockForUpdate()->findOrFail($id);
            abort_unless($invitation->status === 'pending', 422, '邀请已经处理');
            abort_if($invitation->expires_at->isPast(), 422, '邀请已过期');
            if ($data['action'] === 'accept') {
                $requiresSyncConsent = $ledger->isSharedTeam();
                if ($requiresSyncConsent) {
                    abort_unless($request->boolean('agree_sync'), 422, '加入共享团队账本前，请先同意个人收支自动汇总协议');
                }
                $ledger->members()->firstOrCreate(
                    ['user_id' => auth()->id()],
                    [
                        'role' => 'member',
                        'sync_personal' => $requiresSyncConsent,
                        'sync_consented_at' => $requiresSyncConsent ? now() : null,
                    ]
                );
            }
            $invitation->update(['status' => $data['action'] === 'accept' ? 'accepted' : 'rejected']);
            Notification::where('invitation_id', $id)->where('user_id', auth()->id())->update(['status' => 'handled']);
            return response()->json(['code' => 200, 'message' => '邀请已处理', 'data' => null]);
        });
    }

    public function notifications()
    {
        $items = Notification::where('user_id', auth()->id())->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('invitation_id')->orWhereIn('invitation_id', Invitation::select('id')->where('status', 'pending')->where('expires_at', '>', now()));
            })->latest('id')->get();
        return response()->json(['code' => 200, 'message' => 'success', 'data' => $items]);
    }

    public function handle($id)
    {
        $notice = Notification::where('user_id', auth()->id())->findOrFail($id);
        abort_if($notice->invitation_id !== null, 422, '请接受或拒绝邀请');
        $notice->update(['status' => 'handled']);
        return response()->json(['code' => 200, 'message' => '已处理', 'data' => null]);
    }

    public function role(Request $request, $id, $memberId)
    {
        return DB::transaction(function () use ($request, $id, $memberId) {
            $ledger = Ledger::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($ledger->owner_id === auth()->id(), 403, '只有所有者可以设置管理员');
            $member = $ledger->members()->findOrFail($memberId);
            abort_if($member->user_id === $ledger->owner_id, 422, '不能修改所有者角色');
            $data = $request->validate(['role' => 'required|in:admin,member']);
            $member->update($data);
            ActivityLogService::record($ledger->id, 'member.role', "调整成员 #{$member->user_id} 角色为 {$data['role']}", 'ledger_member', $member->id);
            return response()->json(['code' => 200, 'message' => '角色已更新', 'data' => $member]);
        });
    }
}
