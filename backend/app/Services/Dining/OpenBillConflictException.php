<?php

declare(strict_types=1);

namespace App\Services\Dining;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A state conflict of an open bill (closed bill, occupied table, draft items,
 * overtime lock, ...). The code is stable for the POS.
 */
final class OpenBillConflictException extends ConflictHttpException
{
    private function __construct(private readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notOpen(): self
    {
        return new self('open_bill_not_open', 'The open bill is no longer open.');
    }

    public static function tableOccupied(): self
    {
        return new self('table_occupied', 'The selected table already has an open bill.');
    }

    public static function itemAlreadyFired(): self
    {
        return new self('item_already_fired', 'Only draft items can be changed.');
    }

    public static function hasDraftItems(): self
    {
        return new self('has_draft_items', 'Fire or remove the draft items first.');
    }

    public static function emptyBill(): self
    {
        return new self('empty_bill', 'The bill has no active fired item.');
    }

    public static function overtimeLocked(): self
    {
        return new self('shift_overtime_locked', 'The shift is overtime: open and fire are locked.');
    }

    public static function tableHasOpenBill(): self
    {
        return new self('table_has_open_bill', 'The table still has an open bill.');
    }

    public static function areaHasActiveTables(): self
    {
        return new self('area_has_active_tables', 'The area still has active tables.');
    }

    public static function itemNotFired(): self
    {
        return new self('item_not_fired', 'Only fired items can be split.');
    }

    public static function splitLeavesNoFiredItem(): self
    {
        return new self('split_leaves_no_fired_item', 'The source bill must keep at least one fired item.');
    }

    public static function cannotMoveSplitBill(): self
    {
        return new self('cannot_move_split_bill', 'A split group with more than one open bill cannot be moved.');
    }

    public static function cannotModifyEqualSplitShare(): self
    {
        return new self('cannot_modify_equal_split_share', 'Equal split shares cannot add items, void, merge, or split again.');
    }

    public static function equalSplitPartiallySettled(): self
    {
        return new self('equal_split_partially_settled', 'This equal split group already has a settled share and cannot be cancelled.');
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
        ], Response::HTTP_CONFLICT);
    }
}
