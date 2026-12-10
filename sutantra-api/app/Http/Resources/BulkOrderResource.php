<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BulkOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'date' => $this->date?->toDateString(),
            'company' => $this->company,
            'address' => $this->address,
            'itemDescription' => $this->item_description,
            'qty' => (float) $this->qty,
            'price' => (float) $this->price,
            'itemTotal' => (float) $this->item_total,
            'deliveryCharges' => (float) $this->delivery_charges,
            'grandTotal' => (float) $this->grand_total,
            'sellerName' => $this->company_name,
            'sellerAddress' => $this->seller_address,
            'sellerPhone' => $this->seller_phone,
            'fssaiRegistration' => $this->fssai_registration,
            'udyamRegistration' => $this->udyam_registration,
            'invoiceNumber' => $this->invoice_number,
            'invoiceGenerated' => $this->invoice_number !== null && $this->invoice_number !== '',
            'invoiceGeneratedAt' => $this->invoice_generated_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }
}
