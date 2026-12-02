<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Document detail — single document + full upload event timeline.
 * 单据详情 DTO：单据当前态 + 完整事件时间线。
 *
 * This resource MUST receive a Document with preloaded relations.
 * Events are pulled from $this->uploadEvents (preloaded in Service), never queries here.
 */
class DocumentDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Safely extract diagnostic fields from extracted_data — never leak _raw_head.
        // 从 extracted_data 安全提取诊断字段 —— 绝不外泄 _raw_head 原始票据正文。
        $raw = $this->extracted_data;
        $raw = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
        $checks = $raw['_checks'] ?? [];
        $src    = $raw['_source'] ?? null;
        $pver   = $raw['_parser_version'] ?? null;
        $canon  = $raw['_invoice_no_is_canonical'] ?? null;
        $perr   = $raw['_error'] ?? null;

        return [
            'document' => (new DocumentResource($this))->resolve(),
            'parse'    => [
                'invoice_no'            => $this->invoice_no,
                'invoice_date'          => $this->invoice_date,
                'amount'                => $this->amount !== null ? (float) $this->amount : null,
                'tax_amount'            => $this->tax_amount !== null ? (float) $this->tax_amount : null,
                'tax_rate'              => $this->tax_rate,
                'counterparty'          => $this->counterparty,
                'item_name'             => $this->item_name,
                'ocr_confidence'        => $this->ocr_confidence !== null ? (float) $this->ocr_confidence : null,
                'error_message'         => $this->error_message,
                // Diagnostic fields picked from extracted_data — only whitelisted keys.
                // 从 extracted_data 白名单挑诊断字段，绝整包返回。
                'checks'                => $checks,
                'source'                => $src,
                'parser_version'        => $pver,
                'invoice_no_canonical'  => $canon,
                '_error'                => $perr,
            ],
            'events' => (function () {
                $events = DocumentUploadResource::collection($this->whenLoaded('uploadEvents'))->resolve();
                if ($this->reviewed_at) {
                    $events[] = [
                        'id' => 0,
                        'action' => 'reviewed',
                        'action_label' => '已复核',
                        'client_id' => (int) $this->client_id,
                        'from_client_id' => null,
                        'to_client_id' => null,
                        'uploaded_by' => (int) ($this->reviewed_by ?? 0),
                        'uploader_name' => null,
                        'source' => 'pc',
                        'reason' => null,
                        'ip' => null,
                        'created_at' => \Illuminate\Support\Carbon::parse($this->reviewed_at)->toIso8601String(),
                    ];
                }
                return $events;
            })(),
        ];
    }
}
