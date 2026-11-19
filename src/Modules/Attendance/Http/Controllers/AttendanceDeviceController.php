<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Actions\ListAttendanceDevices;
use Modules\Attendance\Actions\RegisterAttendanceDevice;
use Modules\Attendance\Actions\UpdateAttendanceDevice;
use Modules\Attendance\Http\Requests\ListAttendanceDevicesRequest;
use Modules\Attendance\Http\Requests\StoreAttendanceDeviceRequest;
use Modules\Attendance\Http\Requests\UpdateAttendanceDeviceRequest;
use Modules\Attendance\Http\Resources\AttendanceDeviceResource;
use Modules\Attendance\Models\AttendanceDevice;

/**
 * @tags Attendance: devices
 */
final class AttendanceDeviceController extends Controller
{
    /**
     * List fingerprint devices.
     *
     * Requires `attendance.devices` (system_admin, HR). Ordered by name; paginated.
     */
    public function index(ListAttendanceDevicesRequest $request, ListAttendanceDevices $action): AnonymousResourceCollection
    {
        return AttendanceDeviceResource::collection($action->handle($request->activeFilter(), $request->perPage()));
    }

    /**
     * Show a fingerprint device.
     *
     * Requires `attendance.devices`.
     */
    public function show(AttendanceDevice $device): AttendanceDeviceResource
    {
        Gate::authorize('view', $device);

        return new AttendanceDeviceResource($device);
    }

    /**
     * Register a fingerprint device.
     *
     * By its serial number (unique, cannot be changed later). The device can push only while active, and only from
     * the allowed IPs when `allowed_ips` is set (the office's public IP). Requires `attendance.devices`. Audited.
     *
     * @status 201
     */
    public function store(StoreAttendanceDeviceRequest $request, RegisterAttendanceDevice $action): AttendanceDeviceResource
    {
        return new AttendanceDeviceResource($action->handle($request->string('serial_number')->toString(), $request->deviceData()));
    }

    /**
     * Update a fingerprint device.
     *
     * Name, location, allowed IPs (IPs or CIDR ranges; empty = any) and `is_active` (devices are deactivated,
     * never deleted). The serial number cannot be changed. Requires `attendance.devices`. Audited.
     */
    public function update(UpdateAttendanceDeviceRequest $request, AttendanceDevice $device, UpdateAttendanceDevice $action): AttendanceDeviceResource
    {
        return new AttendanceDeviceResource($action->handle($device, $request->deviceData()));
    }
}
