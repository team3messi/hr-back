<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Requests;

/** Plain pagination (`per_page` default 15, max 100); authorization is done by the controller. */
final class PaginationRequest extends ListRequest {}
