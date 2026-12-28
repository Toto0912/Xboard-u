<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketService;
use App\Support\AdminListQuery;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->input('id')) {
            return $this->fetchTicketById($request);
        } else {
            return $this->fetchTickets($request);
        }
    }

    /**
     * Summary of fetchTicketById
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    private function fetchTicketById(Request $request)
    {
        $ticket = Ticket::with('messages', 'user')->find($request->input('id'));

        if (!$ticket) {
            return $this->fail([400202, '工单不存在']);
        }
        $ticket->messages->each(fn($msg) => $msg->setRelation('ticket', $ticket));
        $result = $ticket->toArray();
        $result['user'] = $ticket->user
            ? UserController::transformUserData($ticket->user)
            : null;

        return $this->success($result);
    }

    /**
     * Summary of fetchTickets
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response
     */
    private function fetchTickets(Request $request)
    {
        $request->validate([
            'status' => 'sometimes|integer|in:0,1',
            'reply_status' => 'sometimes|array',
            'reply_status.*' => 'integer|in:0,1',
            'email' => 'sometimes|nullable|string|max:64',
        ]);
        [$page, $pageSize] = AdminListQuery::paginateParams($request, 'current', 'pageSize', 10, 100);
        $ticketModel = Ticket::with('user')
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->integer('status'));
            })
            ->when($request->has('reply_status'), function ($query) use ($request) {
                $query->whereIn('reply_status', $request->input('reply_status'));
            })
            ->when($request->filled('email'), function ($query) use ($request) {
                $query->whereHas('user', function ($q) use ($request) {
                    $q->where('email', 'like', '%' . User::normalizeEmail($request->input('email')) . '%');
                });
            });

        AdminListQuery::applySimple($request, $ticketModel,
            'id user_id subject level reply_status status created_at updated_at');
        $tickets = $ticketModel
            ->latest('updated_at')
            ->paginate(
                perPage: $pageSize,
                page: $page
            );

        // 获取items然后映射转换
        $tickets->through(function ($ticket) {
            $ticketData = $ticket->toArray();
            $ticketData['user'] = $ticket->user
                ? UserController::transformUserData($ticket->user)
                : null;
            return $ticketData;
        });

        return $this->paginate($tickets);
    }

    public function reply(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
            'message' => 'required|string|max:20000'
        ], [
            'id.required' => '工单ID不能为空',
            'id.integer' => '工单ID格式不正确',
            'id.min' => '工单ID格式不正确',
            'message.required' => '消息不能为空',
            'message.max' => '消息内容不能超过20000个字符'
        ]);
        $ticketService = new TicketService();
        $ticketService->replyByAdmin(
            $request->input('id'),
            $request->input('message'),
            $request->user()->id
        );
        return $this->success(true);
    }

    public function close(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1'
        ], [
            'id.required' => '工单ID不能为空',
            'id.integer' => '工单ID格式不正确',
            'id.min' => '工单ID格式不正确'
        ]);
        try {
            $ticket = Ticket::findOrFail($request->input('id'));
            $ticket->status = Ticket::STATUS_CLOSED;
            $ticket->save();
            return $this->success(true);
        } catch (ModelNotFoundException $e) {
            return $this->fail([400202, '工单不存在']);
        } catch (\Exception $e) {
            return $this->fail([500101, '关闭失败']);
        }
    }

    public function show($ticketId)
    {
        $ticket = Ticket::with([
            'user',
            'messages' => function ($query) {
                $query->with(['user']);
            }
        ])->findOrFail($ticketId);

        $ticket->messages->each(fn($msg) => $msg->setRelation('ticket', $ticket));

        return response()->json([
            'data' => $ticket
        ]);
    }
}
