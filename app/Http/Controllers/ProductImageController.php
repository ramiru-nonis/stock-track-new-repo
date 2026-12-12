<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\Response;

class ProductImageController extends Controller
{
    /**
     * Serve product image directly from the database (base64 stored in product_images.data).
     * This is the only place the blob is read.
     */
    public function show(Product $product): Response
    {
        $image = ProductImage::where('product_id', $product->id)->first();

        if (empty($image?->data)) {
            abort(404, 'Image not found.');
        }

        $binaryData = base64_decode($image->data);
        $mimeType = $image->mime ?? 'image/jpeg';

        return response($binaryData, 200, [
            'Content-Type' => $mimeType,
            'Content-Length' => strlen($binaryData),
            'Cache-Control' => 'max-age=86400, public',
        ]);
    }
}
