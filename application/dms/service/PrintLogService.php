<?php
namespace app\dms\service;

use think\Db;

/**
 * 生产批记录打印/补打记录写入服务
 *
 * 为什么单独抽出：批记录的「打印」「补打」现在有两个入口
 *   1. 记录管理 → 生产批记录管理（RecordManage::productionBatchFinishPrint / FinishReprint）
 *   2. 文件生命周期 → 受控打印（DocPrint::finishPrint / finishReprint）
 * 两个入口必须写出完全相同的打印记录、消耗同一个授权、累加同一个次数，
 * 否则同一份批记录在两个模块里看到的「打印日志」会不一致。
 * 因此这里把「校验授权 → 写日志 → 消耗授权 → 累加次数」收敛为一份实现，两个入口只负责取参数。
 *
 * 并发安全：消耗授权用「带条件更新 + 检查影响行数」实现，
 * 两个窗口同时点打印时只有一个能成功，避免重复生成两条打印记录。
 *
 * Class PrintLogService
 * @package app\dms\service
 */
class PrintLogService
{
    /**
     * 完成批记录的打印或补打
     *
     * @param int    $recordId    批记录ID
     * @param string $type        print=整份打印 / reprint=补打
     * @param int    $pageCount   本次实际输出页数
     * @param string $pagesExpr   补打页码回传（如 "3,5"），整份打印忽略
     * @param int    $userId      实际执行打印的用户ID
     * @param string $userName    实际执行打印的用户姓名
     * @return array|\think\response\Json ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function finish($recordId, $type, $pageCount, $pagesExpr, $userId, $userName)
    {
        $recordId = (int) $recordId;
        $type     = ($type === 'reprint') ? 'reprint' : 'print';
        $isReprint = ($type === 'reprint');

        $record = ProductionBatchService::getDetail($recordId);
        if (!$record) {
            return ['code' => 404, 'msg' => '生产批记录不存在'];
        }

        $statusKey  = $isReprint ? 'reprint_status' : 'print_status';
        $wantedAuth = $isReprint
            ? ProductionBatchFlowService::REPRINT_AUTHORIZED
            : ProductionBatchFlowService::PRINT_AUTHORIZED;

        if ($record[$statusKey] !== $wantedAuth) {
            return [
                'code' => 400,
                'msg'  => $isReprint
                    ? '当前不具备补打授权，可能已完成补打，请刷新后查看'
                    : '当前不具备打印授权，可能已完成打印，请刷新后查看',
            ];
        }

        $now = date('Y-m-d H:i:s');

        if ($isReprint) {
            // 优先用前端回传的实际输出页码；缺失时回退到申请时的页码
            $actualPages = ProductionBatchFlowService::parsePageRange($pagesExpr);
            if (empty($actualPages)) {
                $actualPages = ProductionBatchFlowService::parsePageRange($record['reprint_pages']);
            }
            $pageRange = ProductionBatchFlowService::formatPageRange($actualPages);
            $pageCount = ((int) $pageCount > 0) ? (int) $pageCount : count($actualPages);
            if ($pageCount <= 0) {
                $pageCount = 1;
            }
            // 主条形码取本次补打的第一页，便于整批追溯。
            // 补打件条码带 -R{seq} 以区分原件与多次补打，seq = 补打前累计补打次数 + 1。
            $firstPage  = !empty($actualPages) ? $actualPages[0] : 1;
            $reprintSeq = (int) $record['reprint_total'] + 1;
            $barcode    = BarcodeService::reprintPageBarcodeText($recordId, $firstPage, $reprintSeq);
        } else {
            $pageRange = '';
            $pageCount = ((int) $pageCount > 0) ? (int) $pageCount : 1;
            // 主条形码：记录编号 + 第 1 页，便于整份追溯
            $barcode   = BarcodeService::pageBarcodeText($record['record_no'], 1);
        }

        Db::startTrans();
        try {
            // 条件更新消耗授权：影响行数为 0 说明已被其它窗口消耗，直接回滚
            $affected = Db::name(ProductionBatchService::TABLE)
                ->where('id', $recordId)
                ->where($statusKey, $wantedAuth)
                ->update([
                    $statusKey                          => $isReprint
                        ? ProductionBatchFlowService::REPRINT_IDLE
                        : ProductionBatchFlowService::PRINT_IDLE,
                    $isReprint ? 'reprint_total' : 'print_total' => Db::raw(($isReprint ? 'reprint_total' : 'print_total') . ' + 1'),
                    'update_time'                       => $now,
                ]);
            if ((int) $affected <= 0) {
                Db::rollback();
                return [
                    'code' => 400,
                    'msg'  => $isReprint
                        ? '补打授权已被消耗，请刷新后查看'
                        : '打印授权已被消耗，请刷新后查看',
                ];
            }

            Db::name('dms_production_batch_print_log')->insert([
                'record_id'    => $recordId,
                'record_no'    => $record['record_no'],
                'batch_no'     => $record['batch_no'],
                'product_name' => $record['product_name'],
                'print_type'   => $type,
                'page_range'   => $pageRange,
                'remark'       => $isReprint ? ($record['reprint_remark'] ?: '') : '',
                'barcode'      => $barcode,
                'page_count'   => $pageCount,
                'print_time'   => $now,
                // 申请人来自打印/补打申请的发起人，打印人是实际执行打印的当前用户，
                // 两者可能是不同的人，必须分开留痕
                'apply_user_id'   => (int) ($isReprint
                    ? $record['reprint_apply_user_id']
                    : $record['print_apply_user_id']),
                'apply_user_name' => $isReprint
                    ? ($record['reprint_apply_user_name'] ?: '')
                    : ($record['print_apply_user_name'] ?: ''),
                'print_user_id'   => (int) $userId,
                'print_user_name' => (string) $userName,
                'print_workflow_instance_id' => (int) ($isReprint
                    ? $record['reprint_workflow_instance_id']
                    : $record['print_workflow_instance_id']),
                'create_time'  => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[PrintLogService finish] ' . $e->getMessage());
            return [
                'code' => 500,
                'msg'  => $isReprint ? '补打记录写入失败：' . $e->getMessage() : '打印记录写入失败：' . $e->getMessage(),
            ];
        }

        return [
            'code' => 200,
            'msg'  => $isReprint ? '补打完成，已生成打印记录' : '打印完成，已生成打印记录',
            'data' => [
                'print_time' => $now,
                'page_count' => $pageCount,
                'page_range' => $pageRange,
                'barcode'    => $barcode,
            ],
        ];
    }
}
