<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\KnowledgeSave;
use App\Models\Knowledge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KnowledgeController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->filled('id')) {
            $request->validate([
                'id' => 'required|integer|min:1',
            ]);
            $knowledge = Knowledge::find($request->integer('id'));
            if (!$knowledge) {
                return $this->fail([400202, '知识不存在']);
            }
            return $this->success($knowledge->toArray());
        }
        $data = Knowledge::select(['title', 'id', 'updated_at', 'category', 'show'])
            ->orderBy('sort', 'ASC')
            ->get();
        return $this->success($data);
    }

    public function getCategory(Request $request)
    {
        $categories = Knowledge::query()
            ->whereNotNull('category')
            ->select('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->values()
            ->all();
        return $this->success($categories);
    }

    public function save(KnowledgeSave $request)
    {
        $params = $request->validated();
        $id = null;
        if ($request->filled('id')) {
            $request->validate(['id' => 'required|integer|min:1']);
            $id = $request->integer('id');
        }

        return DB::transaction(function () use ($id, $params) {
            if ($id === null) {
                $knowledge = Knowledge::create($params);
                if (!$knowledge) {
                    return $this->fail([500, '创建失败']);
                }
                return $this->success(true);
            }
            $knowledge = Knowledge::lockForUpdate()->find($id);
            if (!$knowledge) {
                return $this->fail([400202, '知识不存在']);
            }
            if (!$knowledge->update($params)) {
                return $this->fail([500, '保存失败']);
            }
            return $this->success(true);
        }, 3);
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
        ], [
            'id.required' => '知识库ID不能为空',
            'id.integer' => '知识库ID格式不正确',
            'id.min' => '知识库ID格式不正确',
        ]);

        return DB::transaction(function () use ($request) {
            $knowledge = Knowledge::lockForUpdate()->find($request->integer('id'));
            if (!$knowledge) {
                return $this->fail([400202, '知识不存在']);
            }
            $knowledge->show = !$knowledge->show;
            if (!$knowledge->save()) {
                return $this->fail([500, '保存失败']);
            }
            return $this->success(true);
        }, 3);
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
                $knowledge = Knowledge::lockForUpdate()->find($id);
                if (!$knowledge) {
                    throw new ApiException('知识不存在', 400);
                }
                $knowledge->timestamps = false;
                $knowledge->update(['sort' => $k + 1]);
            }
            return $this->success(true);
        }, 3);
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1',
        ], [
            'id.required' => '知识库ID不能为空',
            'id.integer' => '知识库ID格式不正确',
            'id.min' => '知识库ID格式不正确',
        ]);
        $knowledge = Knowledge::find($request->integer('id'));
        if (!$knowledge) {
            return $this->fail([400202, '知识不存在']);
        }
        if (!$knowledge->delete()) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }
}
