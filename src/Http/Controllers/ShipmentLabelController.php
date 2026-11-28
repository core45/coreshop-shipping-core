<?php

declare(strict_types=1);

namespace Core45\Shipping\Http\Controllers;

use Core45\Shipping\Contracts\Capabilities\ProvidesBulkLabels;
use Core45\Shipping\Exceptions\ShipmentOperationFailed;
use Core45\Shipping\Models\Shipment;
use Core45\Shipping\Shipments\Data\ShipmentLabel;
use Core45\Shipping\Shipments\ShipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams labels to an authenticated admin. Each shipment is checked against
 * ShipmentPolicy::downloadLabel; the file is never stored and never cached.
 */
final class ShipmentLabelController
{
    public function show(Shipment $shipment, ShipmentService $shipments): Response
    {
        Gate::authorize('downloadLabel', $shipment);

        try {
            return $this->download($shipments->label($shipment));
        } catch (ShipmentOperationFailed $exception) {
            return $this->failure($exception);
        }
    }

    public function bulk(Request $request, ShipmentService $shipments): Response
    {
        $validated = $request->validate([
            'shipments' => ['required', 'array', 'min:1', 'max:'.ProvidesBulkLabels::MAX_LABELS],
            'shipments.*' => ['integer', 'distinct'],
        ]);

        /** @var list<int> $ids */
        $ids = array_map(intval(...), array_values($validated['shipments']));
        $found = Shipment::query()->whereIn('id', $ids)->orderBy('id')->get();

        if ($found->count() !== count($ids)) {
            abort(404);
        }

        foreach ($found as $shipment) {
            Gate::authorize('downloadLabel', $shipment);
        }

        try {
            return $this->download($shipments->bulkLabels(array_values($found->all())));
        } catch (ShipmentOperationFailed $exception) {
            return $this->failure($exception);
        }
    }

    private function download(ShipmentLabel $label): Response
    {
        $filename = basename(str_replace('\\', '/', $label->filename));

        return new Response($label->content, Response::HTTP_OK, [
            'Content-Type' => $label->mimeType,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, 'label'),
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function failure(ShipmentOperationFailed $exception): Response
    {
        return new Response($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
