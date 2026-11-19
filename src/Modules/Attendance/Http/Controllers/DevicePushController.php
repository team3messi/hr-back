<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Attendance\Actions\ReceiveDevicePush;
use Modules\Attendance\Services\DevicePush\AdmsProtocol;
use Modules\Attendance\Services\DevicePush\DeviceGate;

/**
 * ZKTeco ADMS push endpoints (/iclock/…, outside /api/v1). Authenticated by the registered serial number and
 * the device's IP allow-list (DeviceGate), not by a token. Every reply is text/plain, as the device expects.
 *
 * Not part of the JSON API for hr-front, so they are hidden from the API docs.
 */
final class DevicePushController extends Controller
{
    public function __construct(private DeviceGate $gate) {}

    /** GET /iclock/cdata?SN=…&options=all: handshake (the device asks for its options). */
    public function handshake(Request $request, AdmsProtocol $protocol): Response
    {
        $device = $this->gate->authenticate($request);

        return $this->text($protocol->handshake($device->serial_number));
    }

    /** POST /iclock/cdata?SN=…&table=ATTLOG: attendance records (other tables are acknowledged and ignored). */
    public function receive(Request $request, ReceiveDevicePush $action): Response
    {
        $device = $this->gate->authenticate($request);
        $table = $request->query('table');

        return $this->text($action->handle($device, is_string($table) ? $table : null, $request->getContent()));
    }

    /** GET /iclock/getrequest?SN=…: the device polls for commands; none are sent for now. */
    public function pollCommands(Request $request): Response
    {
        $this->gate->authenticate($request);

        return $this->text('OK');
    }

    /** POST /iclock/devicecmd?SN=…: results of commands (none are sent); acknowledged. */
    public function commandResult(Request $request): Response
    {
        $this->gate->authenticate($request);

        return $this->text('OK');
    }

    private function text(string $body): Response
    {
        return response($body, Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
