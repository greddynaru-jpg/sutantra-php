<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customerCode' => $this->customer_code,
            'userId' => $this->user_id,
            'userName' => $this->whenLoaded('user', fn () => $this->user?->name),
            'userEmail' => $this->whenLoaded('user', fn () => $this->user?->email),
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'status' => $this->status,
            'billingName' => $this->billing_name,
            'billingPhone' => $this->billing_phone,
            'billingEmail' => $this->billing_email,
            'billingAddress' => $this->billing_address,
            'billingCity' => $this->billing_city,
            'billingState' => $this->billing_state,
            'billingPincode' => $this->billing_pincode,
            'deliverySameAsBilling' => $this->delivery_same_as_billing,
            'deliveryName' => $this->delivery_name,
            'deliveryPhone' => $this->delivery_phone,
            'deliveryAddress' => $this->delivery_address,
            'deliveryCity' => $this->delivery_city,
            'deliveryState' => $this->delivery_state,
            'deliveryPincode' => $this->delivery_pincode,
            'notes' => $this->notes,
            'createdAt' => $this->created_at,
            'updatedAt' => $this->updated_at,
        ];
    }
}
