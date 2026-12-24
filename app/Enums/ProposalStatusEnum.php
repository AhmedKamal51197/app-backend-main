<?php

namespace App\Enums;

use App\Traits\EnumToArray;

/**
 * A class defines the proposal status enums
 */
enum ProposalStatusEnum: string
{
    use EnumToArray;

    case DRAFT = 'draft';
    case PENDING = 'pending';
    // hired: the client paid for this proposal
    case ACCEPTED = 'accepted';
    // the client hired another freelancer
    case REJECTED = 'rejected';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case DISPUTED = 'disputed';
    case REFUNDED = 'refunded';
    case CANCELLED = 'cancelled';
    case CANCEL_PENDING = 'cancel_pending';
}
