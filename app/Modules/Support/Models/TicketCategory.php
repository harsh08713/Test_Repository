<?php

namespace App\Modules\Support\Models;

use App\Modules\Shared\Models\TenantModel;
use App\Modules\Support\Policies\TicketCategoryPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;

/**
 * What a support ticket is about (complaint, installation, warranty claim…): a plain master, with the priority a new ticket of the kind starts at.
 *
 * @property string $code
 * @property string $name
 * @property string $default_priority
 */
#[Fillable(['code', 'name', 'default_priority', 'status', 'remarks'])]
#[UsePolicy(TicketCategoryPolicy::class)]
class TicketCategory extends TenantModel {}
