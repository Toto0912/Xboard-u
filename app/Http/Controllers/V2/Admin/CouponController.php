<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CouponGenerate;
use App\Models\Coupon;
use App\Models\Order;
use App\Exceptions\ApiException;
use App\Services\PlanReferenceService;
use App\Support\AdminListQuery;
use App\Support\SpreadsheetSafe;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CouponController extends Controller
{
    public function fetch(Request $request)
    {
        [$current, $pageSize] = AdminListQuery::paginateParams($request, 'current', 'pageSize', 10, 100);
        $builder = Coupon::query();
        AdminListQuery::applySimple($request, $builder,
            'id name code type value limit_use limit_use_with_user started_at ended_at created_at updated_at');
        $coupons = $builder
            ->orderBy('created_at', 'desc')
            ->paginate($pageSize, ["*"], 'page', $current);
        return $this->paginate($coupons);
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer|min:1',
            'show' => 'nullable|boolean'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.integer' => '优惠券ID必须为数字',
            'id.min' => '优惠券ID必须为数字'
        ]);
        try {
            return DB::transaction(function () use ($params) {
                $coupon = Coupon::lockForUpdate()->find($params['id']);
                if (!$coupon) {
                    return $this->fail([400202, '优惠券不存在']);
                }
                unset($params['id']);
                if (!$coupon->update($params)) {
                    return $this->fail([500, '保存失败']);
                }
                return $this->success(true);
            }, 3);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error($e);
            return $this->fail([500, '保存失败']);
        }
    }

    public function show(Request $request)
    {
        $request->validate([
            'id' => 'required|integer|min:1'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.integer' => '优惠券ID必须为数字',
            'id.min' => '优惠券ID必须为数字'
        ]);
        return DB::transaction(function () use ($request) {
            $coupon = Coupon::lockForUpdate()->find($request->integer('id'));
            if (!$coupon) {
                return $this->fail([400202, '优惠券不存在']);
            }
            $coupon->show = !$coupon->show;
            if (!$coupon->save()) {
                return $this->fail([500, '保存失败']);
            }
            return $this->success(true);
        }, 3);
    }

    public function generate(CouponGenerate $request)
    {
        if ($request->input('generate_count')) {
            return $this->multiGenerate($request);
        }

        $params = $request->validated();
        try {
            return DB::transaction(function () use ($request, $params) {
                PlanReferenceService::lock($params['limit_plan_ids'] ?? []);
                if (!$request->input('id')) {
                    if (!isset($params['code'])) {
                        $params['code'] = Helper::randomChar(8);
                    }
                    if (!Coupon::create($params)) {
                        return $this->fail([500, '创建失败']);
                    }
                } else {
                    $coupon = Coupon::lockForUpdate()->find($request->input('id'));
                    if (!$coupon) {
                        return $this->fail([400202, '优惠券不存在']);
                    }
                    $update = $params;
                    unset($update['id']);
                    $coupon->update($update);
                }
                return $this->success(true);
            }, 3);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error($e);
            return $this->fail([500, '保存失败']);
        }

    }

    private function multiGenerate(CouponGenerate $request)
    {
        $coupons = [];
        $coupon = $request->validated();
        $coupon['created_at'] = $coupon['updated_at'] = time();
        $coupon['show'] = 1;
        unset($coupon['generate_count']);
        for ($i = 0; $i < $request->input('generate_count'); $i++) {
            $coupon['code'] = Helper::randomChar(8);
            array_push($coupons, $coupon);
        }
        try {
            DB::transaction(function () use ($coupons) {
                PlanReferenceService::lock($coupons[0]['limit_plan_ids'] ?? []);
                foreach (array_chunk($coupons, 50) as $chunk) {
                    Coupon::insert(array_map(function ($item) {
                        foreach (['limit_plan_ids', 'limit_period'] as $key) {
                            if (isset($item[$key])) {
                                $item[$key] = json_encode($item[$key], JSON_THROW_ON_ERROR);
                            }
                        }
                        return $item;
                    }, $chunk));
                }
            });
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            return $this->fail([500, '生成失败']);
        }

        return response()->streamDownload(function () use ($coupons) {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['名称', '类型', '金额或比例', '开始时间', '结束时间', '可用次数', '可用于订阅', '券码', '生成时间'], ',', '"', '', "\r\n");
            foreach ($coupons as $coupon) {
                fputcsv($stream, SpreadsheetSafe::row([
                    $coupon['name'], $coupon['type'] == 1 ? '金额' : '比例',
                    $coupon['type'] == 1 ? $coupon['value'] / 100 : $coupon['value'],
                    date('Y-m-d H:i:s', $coupon['started_at']), date('Y-m-d H:i:s', $coupon['ended_at']),
                    $coupon['limit_use'] ?? '不限制', isset($coupon['limit_plan_ids']) ? implode('/', $coupon['limit_plan_ids']) : '不限制',
                    $coupon['code'], date('Y-m-d H:i:s', $coupon['created_at']),
                ]), ',', '"', '', "\r\n");
            }
            fclose($stream);
        }, 'coupons.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '优惠券ID不能为空',
            'id.numeric' => '优惠券ID必须为数字'
        ]);
        return DB::transaction(function () use ($request) {
            $coupon = Coupon::lockForUpdate()->find($request->input('id'));
            if (!$coupon) {
                return $this->fail([400202, '优惠券不存在']);
            }
            if (Order::where('coupon_id', $coupon->id)->exists()) {
                return $this->fail([409, '该优惠券已被订单引用，请改为停用']);
            }
            if (!$coupon->delete()) {
                return $this->fail([500, '删除失败']);
            }

            return $this->success(true);
        }, 3);
    }
}
