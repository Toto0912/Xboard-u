<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NoticeSave;
use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NoticeController extends Controller
{
    public function fetch(Request $request)
    {
        return $this->success(
            Notice::orderBy('sort', 'ASC')
                ->orderBy('id', 'DESC')
                ->get()
        );
    }

    public function save(NoticeSave $request)
    {
        $data = $request->only([
            'title',
            'content',
            'img_url',
            'tags',
            'show',
            'popup'
        ]);
        $id = null;
        if ($request->filled('id')) {
            $request->validate(['id' => 'required|integer|min:1']);
            $id = $request->integer('id');
        }

        if ($id === null) {
            if (!Notice::create($data)) {
                return $this->fail([500, '保存失败']);
            }
        } else {
            $notice = Notice::find($id);
            if (!$notice) {
                return $this->fail([400202, '公告不存在']);
            }
            if (!$notice->update($data)) {
                return $this->fail([500, '保存失败']);
            }
        }
        return $this->success(true);
    }

    public function update(NoticeSave $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        return $this->save($request);
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
        ], [
            'id.required' => '公告ID不能为空',
            'id.integer' => '公告ID格式不正确',
            'id.min' => '公告ID格式不正确',
        ]);

        return DB::transaction(function () use ($request) {
            $notice = Notice::lockForUpdate()->find($request->integer('id'));
            if (!$notice) {
                return $this->fail([400202, '公告不存在']);
            }
            $notice->show = $notice->show ? 0 : 1;
            if (!$notice->save()) {
                return $this->fail([500, '保存失败']);
            }
            return $this->success(true);
        }, 3);
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
        ], [
            'id.required' => '公告ID不能为空',
            'id.integer' => '公告ID格式不正确',
            'id.min' => '公告ID格式不正确',
        ]);
        $notice = Notice::find($request->integer('id'));
        if (!$notice) {
            return $this->fail([400202, '公告不存在']);
        }
        if (!$notice->delete()) {
            return $this->fail([500, '删除失败']);
        }
        return $this->success(true);
    }

    public function sort(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array|max:1000',
            'ids.*' => 'required|integer|min:1|distinct',
        ], [
            'ids.required' => '参数有误',
            'ids.array' => '参数有误',
            'ids.max' => '参数有误',
            'ids.*.integer' => '参数有误',
            'ids.*.min' => '参数有误',
            'ids.*.distinct' => '参数有误',
        ]);

        return DB::transaction(function () use ($params) {
            foreach ($params['ids'] as $k => $id) {
                $notice = Notice::lockForUpdate()->find($id);
                if (!$notice) {
                    throw new ApiException('公告不存在', 400);
                }
                $notice->update(['sort' => $k + 1]);
            }
            return $this->success(true);
        }, 3);
    }
}
