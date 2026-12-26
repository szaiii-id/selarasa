<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stable 409 for purchasing workflow, 3-way match and AP conflicts
 * (PRD-SR-PUR-001 v1).
 */
final class PurchasingConflictException extends ConflictHttpException implements DomainException
{
    public const CODE_INVALID_STATUS = 'invalid_status';

    public const CODE_VERSION_CONFLICT = 'version_conflict';

    public const CODE_OUTLET_CONTEXT = 'outlet_context_mismatch';

    public const CODE_GR_EXCEEDS_PO_REMAINING = 'gr_exceeds_po_remaining';

    public const CODE_INVOICE_EXCEEDS_GR = 'invoice_exceeds_goods_receipt';

    public const CODE_DUPLICATE_INVOICE_NUMBER = 'duplicate_invoice_number';

    public const CODE_INVOICE_OVERPAYMENT = 'invoice_overpayment';

    public const CODE_INVOICE_NOT_VOIDABLE = 'invoice_not_voidable';

    public const CODE_PO_HAS_GOODS_RECEIPTS = 'po_has_goods_receipts';

    public const CODE_PO_HAS_DRAFT_RECEIPTS = 'po_has_draft_receipts';

    public const CODE_ITEMS_NOT_EDITABLE = 'items_not_editable';

    public const CODE_BASELINE_MISSING = 'inventory_target_needs_cost_baseline';

    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidStatus(string $entity, string $current, string $action): self
    {
        return new self(self::CODE_INVALID_STATUS, "{$entity} is in status '{$current}' and cannot {$action}.");
    }

    public static function versionConflict(string $entity, int $expected, int $actual): self
    {
        return new self(
            self::CODE_VERSION_CONFLICT,
            "The {$entity} version is {$actual}, but the request expected {$expected}. Reload and try again."
        );
    }

    public static function outletContextMismatch(int $outletId): self
    {
        return new self(
            self::CODE_OUTLET_CONTEXT,
            "The active outlet ({$outletId}) does not own this purchasing document."
        );
    }

    /**
     * @param  list<array{purchase_order_item_id:int, raw_material_id:int, sku:string, remaining:string, requested:string}>  $items
     */
    public static function goodsReceiptExceedsPo(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} (remaining {$row['remaining']}, requested {$row['requested']})",
            $items
        );

        return new self(
            self::CODE_GR_EXCEEDS_PO_REMAINING,
            'Goods receipt exceeds the remaining purchase order quantity: '.implode(', ', $labels).'.',
            $items,
        );
    }

    /**
     * @param  list<array{purchase_order_item_id:int, raw_material_id:int, sku:string, available:string, requested:string}>  $items
     */
    public static function invoiceExceedsReceipt(array $items): self
    {
        $labels = array_map(
            static fn (array $row): string => "{$row['sku']} (received not yet invoiced {$row['available']}, billed {$row['requested']})",
            $items
        );

        return new self(
            self::CODE_INVOICE_EXCEEDS_GR,
            'Supplier invoice exceeds received goods quantity: '.implode(', ', $labels).'.',
            $items,
        );
    }

    public static function duplicateInvoiceNumber(string $normalized): self
    {
        return new self(
            self::CODE_DUPLICATE_INVOICE_NUMBER,
            "Supplier invoice number '{$normalized}' has already been recorded for this supplier."
        );
    }

    public static function invoiceOverpayment(string $remaining, string $requested): self
    {
        return new self(
            self::CODE_INVOICE_OVERPAYMENT,
            "Payment {$requested} exceeds the remaining invoice balance {$remaining}."
        );
    }

    public static function invoiceNotVoidable(string $reason): self
    {
        return new self(self::CODE_INVOICE_NOT_VOIDABLE, $reason);
    }

    public static function poHasReceipts(string $reason): self
    {
        return new self(self::CODE_PO_HAS_GOODS_RECEIPTS, $reason);
    }

    public static function poHasDraftReceipts(): self
    {
        return new self(
            self::CODE_PO_HAS_DRAFT_RECEIPTS,
            'Purchase order still has draft goods receipts; cancel those drafts first.'
        );
    }

    public static function itemsNotEditable(): self
    {
        return new self(
            self::CODE_ITEMS_NOT_EDITABLE,
            'Purchase order items cannot be removed after creation; update quantities or add new items on a draft PO.'
        );
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->details,
            'errors' => $this->details,
        ], Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }
}
