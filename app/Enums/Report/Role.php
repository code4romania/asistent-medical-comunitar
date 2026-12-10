<?php

declare(strict_types=1);

namespace App\Enums\Report;

use CommitGlobal\Enums\Concerns\Arrayable;
use CommitGlobal\Enums\Concerns\Comparable;
use Filament\Support\Contracts\HasLabel;

enum Role: string implements HasLabel
{
    use Arrayable;
    use Comparable;

    case NURSE = 'nurse';
    case MEDIATOR = 'mediator';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::NURSE => __('report.role.nurse'),
            self::MEDIATOR => __('report.role.mediator'),
        };
    }
}
