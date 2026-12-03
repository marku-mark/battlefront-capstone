<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Chatbot\ChatbotPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChatbotResponseResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message' => app(ChatbotPresentation::class)->plainText($this->resource['presentation'] ?? [], $this->resource['message']),
            ...isset($this->resource['presentation']) ? ['presentation' => $this->resource['presentation']] : [],
            'source' => $this->resource['source'],
            'context_token' => $this->resource['context_token'],
            'language' => $this->resource['language'] ?? 'en',
            'retain_in_browser' => $this->resource['retain_in_browser'] ?? false,
            ...isset($this->resource['context_status']) ? ['context_status' => $this->resource['context_status']] : [],
        ];
    }

    public function withResponse(Request $request, JsonResponse $response): void
    {
        $response->headers->set('Cache-Control', 'no-store, private');
    }
}
