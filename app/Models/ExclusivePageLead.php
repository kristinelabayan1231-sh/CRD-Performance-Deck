<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A lead set aside for one exclusive CRA: from an unpublished page's old orders (PageLeadImport, ExclusiveLeads::PAGE), or
 * a free buddy's customer dealt out evenly (SharedBuddySplit, page_id "buddy:<account>", ExclusiveLeads::SHARED). It waits
 * unassigned in the pool until that CRA's list takes it, a daily share at a time. No other CRA gets it.
 */
#[Fillable(['lead_id', 'user_id', 'page_id'])]
class ExclusivePageLead extends Model {}
