<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A lead from an unpublished page's old orders set aside for one exclusive CRA (PageLeadImport): it waits unassigned in the
 * pool until that CRA's list takes it, a daily share at a time (ExclusiveLeads::PAGE). No other CRA gets it.
 */
#[Fillable(['lead_id', 'user_id', 'page_id'])]
class ExclusivePageLead extends Model {}
