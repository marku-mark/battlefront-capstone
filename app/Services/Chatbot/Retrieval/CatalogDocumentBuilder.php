<?php

namespace App\Services\Chatbot\Retrieval;

use App\Models\Product;
use App\Services\Chatbot\ChatbotProductRanking;

class CatalogDocumentBuilder
{
    /**
     * @return array<string,mixed> */
    public function build(Product $product, ?string $embeddingModel = null, bool $productFocused = false): array
    {
        $product->loadMissing(['category', 'tags', 'componentProfile.currentApprovedRevision']);
        $profile = $product->componentProfile;
        $revision = $profile?->review_status === 'approved'
            ? $profile->currentApprovedRevision
            : null;
        $classification = app(ChatbotProductRanking::class)->classify($product->category->name, $product->name);
        if ($classification['product_family'] === 'unknown' && $revision !== null) {
            $classification = ['product_family' => $profile->component_type, 'product_role' => 'main'];
        }
        $data = [
            ...$classification,
            'schema_version' => ($embeddingModel ?? config('ai_integration.embedding.model')) === 'gemini-embedding-2' ? 3 : 2,
            'embedding_model' => $embeddingModel ?? (string) config('ai_integration.embedding.model'),
            'embedding_dimensions' => (int) config('ai_integration.embedding.dimensions'),
            'product_id' => (int) $product->id,
            'product_code' => $product->product_code,
            'name' => $product->name,
            'brand' => $product->brand,
            'category_id' => (int) $product->category_id,
            'category' => $product->category->name,
            'tags' => $product->tags->pluck('name')->sort()->values()->all(),
            'component_type' => $revision ? $profile->component_type : null,
            'specification_revision' => $revision?->revision,
            'specifications' => $revision->specifications ?? [],
        ];
        $description = strip_tags($product->description ?? '');
        if ($productFocused) {
            $data['document_format'] = 'product-focused-v1';
            $fields = [
                'Product' => [$data['name'], 220], 'Model or SKU' => [$data['product_code'], 100],
                'Category' => [$data['category'], 120], 'Brand' => [$data['brand'], 100],
                'Tags' => [implode(', ', $data['tags']), 200],
                'Approved specifications' => [$revision === null ? '' : json_encode($data['specifications'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 500],
                'Description' => [$description, 500],
            ];
            $lines = [];
            $truncated = false;
            foreach ($fields as $label => [$value, $limit]) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $lines[] = $label.': '.mb_strcut($value, 0, $limit, 'UTF-8');
                    $truncated = $truncated || strlen($value) > $limit;
                }
            }
            $focusedText = implode("\n", $lines);
            $data['text'] = mb_strcut($focusedText, 0, 1801, 'UTF-8');
            $data['truncated'] = $truncated || strlen($focusedText) > 1801;
        } else {
            $text = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $data['text'] = mb_strcut($text, 0, 1300, 'UTF-8')."\n".mb_strcut($description, 0, 500, 'UTF-8');
            $data['truncated'] = strlen($text) > 1300 || strlen($description) > 500;
        }
        $data['hash'] = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return $data;
    }
}
