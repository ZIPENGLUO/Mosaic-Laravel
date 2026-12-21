<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\Ledger;
use App\Services\ActivityLogService;
use Illuminate\Http\Request;

/**
 * 财务日历日程提醒增删改控制器。
 */
class CalendarEventController extends Controller
{
    public function store(Request $request, $id)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $data = $request->validate([
            'title' => 'required|string|max:120',
            'event_date' => 'required|date_format:Y-m-d',
            'event_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'amount_hint' => 'nullable|numeric|min:0',
            'note' => 'nullable|string|max:500',
        ]);

        $event = CalendarEvent::create([
            'ledger_id' => $ledger->id,
            'created_by' => auth()->id(),
            'title' => trim($data['title']),
            'event_date' => $data['event_date'],
            'event_time' => ! empty($data['event_time']) ? $data['event_time'] : null,
            'amount_hint' => array_key_exists('amount_hint', $data) && $data['amount_hint'] !== null
                ? round((float) $data['amount_hint'], 2)
                : null,
            'status' => 'pending',
            'note' => array_key_exists('note', $data) ? ($data['note'] !== null ? trim($data['note']) : null) : null,
        ]);

        $event->load('creator:id,name,avatar');

        ActivityLogService::record(
            $ledger->id,
            'calendar_event.create',
            sprintf('新增日历日程「%s」（%s）', $event->title, $data['event_date']),
            'calendar_event',
            $event->id
        );

        return response()->json([
            'code' => 200,
            'message' => '日程已创建',
            'data' => $this->format($event),
        ], 201);
    }

    public function update(Request $request, $id, $eventId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $event = CalendarEvent::query()
            ->where('ledger_id', $ledger->id)
            ->find($eventId);

        if (! $event) {
            return $this->fail(404, '日程不存在');
        }

        if (! $this->canModify($ledger, $event)) {
            return $this->fail(403, '无权修改他人创建的日程');
        }

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:120',
            'event_date' => 'sometimes|required|date_format:Y-m-d',
            'event_time' => ['sometimes', 'nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'amount_hint' => 'sometimes|nullable|numeric|min:0',
            'status' => 'sometimes|required|in:pending,done',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        if (array_key_exists('title', $data)) {
            $event->title = trim($data['title']);
        }
        if (array_key_exists('event_date', $data)) {
            $event->event_date = $data['event_date'];
        }
        if (array_key_exists('event_time', $data)) {
            $event->event_time = ! empty($data['event_time']) ? $data['event_time'] : null;
        }
        if (array_key_exists('amount_hint', $data)) {
            $event->amount_hint = $data['amount_hint'] !== null ? round((float) $data['amount_hint'], 2) : null;
        }
        if (array_key_exists('status', $data)) {
            $event->status = $data['status'];
        }
        if (array_key_exists('note', $data)) {
            $event->note = $data['note'] !== null ? trim($data['note']) : null;
        }

        $event->save();
        $event->load('creator:id,name,avatar');

        $statusLabel = $event->status === 'done' ? '已完成' : '待办';
        ActivityLogService::record(
            $ledger->id,
            'calendar_event.update',
            sprintf('更新日历日程「%s」（%s）', $event->title, $statusLabel),
            'calendar_event',
            $event->id
        );

        return response()->json([
            'code' => 200,
            'message' => '日程已更新',
            'data' => $this->format($event),
        ]);
    }

    public function destroy($id, $eventId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $event = CalendarEvent::query()
            ->where('ledger_id', $ledger->id)
            ->find($eventId);

        if (! $event) {
            return $this->fail(404, '日程不存在');
        }

        if (! $this->canModify($ledger, $event)) {
            return $this->fail(403, '无权删除他人创建的日程');
        }

        $title = $event->title;
        $date = $event->event_date?->format('Y-m-d') ?? '';
        $event->delete();

        ActivityLogService::record(
            $ledger->id,
            'calendar_event.delete',
            sprintf('删除日历日程「%s」（%s）', $title, $date),
            'calendar_event',
            (int) $eventId
        );

        return response()->json([
            'code' => 200,
            'message' => '日程已删除',
            'data' => null,
        ]);
    }

    /**
     * @return array{0: ?Ledger, 1: mixed}
     */
    private function resolveLedgerMember($id): array
    {
        $ledger = Ledger::find($id);
        if (! $ledger) {
            return [null, $this->fail(404, '账本不存在')];
        }

        $userId = auth()->id();
        if ($ledger->owner_id !== $userId && ! $ledger->hasMember($userId)) {
            return [null, $this->fail(403, '无权访问该账本')];
        }

        return [$ledger, null];
    }

    private function canModify(Ledger $ledger, CalendarEvent $event): bool
    {
        $userId = auth()->id();
        return $event->created_by === $userId
            || $ledger->owner_id === $userId
            || in_array($ledger->roleOf($userId), ['owner', 'admin'], true);
    }

    private function format(CalendarEvent $e): array
    {
        return [
            'id' => $e->id,
            'ledger_id' => $e->ledger_id,
            'created_by' => $e->created_by,
            'title' => $e->title,
            'event_date' => $e->event_date?->format('Y-m-d'),
            'event_time' => $e->event_time,
            'amount_hint' => $e->amount_hint !== null ? (float) $e->amount_hint : null,
            'status' => $e->status,
            'note' => $e->note,
            'creator' => $e->relationLoaded('creator') && $e->creator ? [
                'id' => $e->creator->id,
                'name' => $e->creator->name,
                'avatar' => $e->creator->avatar ?? null,
            ] : null,
        ];
    }

    private function fail(int $status, string $message)
    {
        return response()->json([
            'code' => $status,
            'message' => $message,
            'data' => null,
        ], $status);
    }
}
