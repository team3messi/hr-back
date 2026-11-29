<?php

declare(strict_types=1);

return [
    'handover_to_self' => 'You cannot hand items over to yourself: another storekeeper (or HR) must do it.',
    'units' => [
        'piece' => 'piece', 'box' => 'box', 'pack' => 'pack', 'ream' => 'ream',
        'set' => 'set', 'kg' => 'kg', 'litre' => 'litre', 'metre' => 'metre',
    ],
    'request_statuses' => [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'partially_handed_over' => 'Partially handed over',
        'handed_over' => 'Handed over',
        'closed' => 'Closed',
    ],

    // Quantities and stock
    'quantity_invalid' => 'Enter a quantity with at most 3 decimals.',
    'quantity_whole' => 'Items counted in :unit take whole numbers only.',
    'quantity_positive' => 'The quantity must be more than 0.',
    'insufficient_stock' => 'Not enough stock of :item (available: :available).',
    'locked_after_movements' => 'This cannot change once the item has stock movements.',
    'serials_returnable_only' => 'Only returnable items can be tracked by serial number.',
    'serials_count_mismatch' => 'Give one serial number per unit.',
    'serials_exist' => 'These serial numbers already exist: :serials.',
    'units_count_mismatch' => 'Choose one unit per item quantity.',
    'initial_stock_reason' => 'Opening quantity when the item was added',
    'units_not_tracked' => 'This item is not tracked by serial number.',
    'unit_not_of_item' => 'This unit does not belong to the item.',
    'unit_wrong_status' => 'Unit :serial is not available for this operation.',
    'item_inactive' => 'This item is not available.',
    'item_twice' => 'Each item can appear only once.',

    // Requests
    'shared_not_allowed' => 'Only the department manager can request shared custody for it.',
    'request_not_pending' => 'This request is no longer pending.',
    'requester_inactive' => 'The requester is no longer employed: the rest of this request cannot be handed over.',
    'cancelled_terminated' => 'Closed automatically: the requester was terminated.',
    'request_not_ready' => 'This request is not ready to be handed over.',
    'request_not_closable' => 'Only an approved or partially handed-over request can be closed.',
    'line_not_of_request' => 'This line does not belong to the request.',
    'cannot_raise' => 'Quantities can only be lowered (requested: :requested).',
    'more_than_remaining' => 'More than what remains to hand over (:remaining).',
    'lines_required' => 'Add at least one line.',

    // Handovers
    'recipient_invalid' => 'Unknown recipient.',
    'receiver_required' => 'Choose who receives it: the department has no active manager.',
    'receiver_not_in_department' => 'The receiver must belong to the department.',
    'not_receiver' => 'Only the receiving employee can acknowledge this handover.',
    'already_acknowledged' => 'This handover was already acknowledged.',
    'import_already_applied' => 'This import has already been applied.',
    'import_invalid' => 'The import has errors.',
    'room_not_of_department' => 'Choose an active room of the receiving department.',
    'import_uploader_forbidden' => 'The uploader may no longer apply this import.',
];
