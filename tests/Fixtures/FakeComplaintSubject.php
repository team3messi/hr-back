<?php

declare(strict_types=1);

namespace Modules\Complaints\Testing;

use Illuminate\Database\Eloquent\Model;

/** A stand-in model in the Complaints namespace, for the audit-log refusal test. */
final class FakeComplaintSubject extends Model {}
