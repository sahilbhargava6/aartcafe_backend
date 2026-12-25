<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Support\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index()
    {
        return response()->json(Order::orderBy('id', 'desc')->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_name'        => 'required|string|max:255',
            'customer_email'       => 'nullable|email|max:255',
            'customer_phone'       => 'required|string|max:50',
            'items'                => 'required|array|min:1|max:50',
            'items.*.id'           => 'nullable',
            'items.*.product_id'   => 'nullable|integer',
            'items.*.option_ids'   => 'nullable|array',
            'items.*.option_ids.*' => 'integer',
            'items.*.quantity'     => 'required|integer|min:1|max:100',
            'items.*.price_on_request' => 'nullable|boolean',
            // Only used when it is one of the product's photos, so it is never rejected (some
            // product photos are long data: URLs)
            'items.*.image'        => 'nullable|string',
            // What the customer typed for an item (names, dates, a note): kept with the order
            'items.*.details'          => 'nullable|array|max:20',
            'items.*.details.*.name'   => 'required|string|max:100',
            'items.*.details.*.value'  => 'nullable|string|max:1000',
            'reference_image'      => 'nullable|string|max:1024',
            'custom_request'       => 'nullable|string|max:2000',
        ]);

        // A number the shop can call or WhatsApp: 10 digits for India (+91 / a leading 0 allowed,
        // spaces and dashes ignored), or 8–15 digits for a number written with another country code
        $digits = preg_replace('/\D/', '', $validated['customer_phone']);
        $foreign = str_starts_with(trim($validated['customer_phone']), '+') && !str_starts_with($digits, '91');
        if (!$foreign) {
            if (strlen($digits) === 12 && str_starts_with($digits, '91')) $digits = substr($digits, 2);
            elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) $digits = substr($digits, 1);
        }
        if ($foreign ? (strlen($digits) < 8 || strlen($digits) > 15) : strlen($digits) !== 10) {
            throw ValidationException::withMessages(['customer_phone' => 'Please enter your 10-digit mobile number, e.g. 98100 12345.']);
        }

        // Prices, titles and the total are always computed here from the database;
        // anything price-related sent by the browser is ignored.
        $items = [];
        $total = 0;
        foreach ($validated['items'] as $i => $item) {
            $line = $this->priceLine($item);
            if (is_string($line)) {
                throw ValidationException::withMessages(["items.$i" => $line]);
            }
            $items[] = $line;
            $total += $line['price'] * $line['quantity'];
        }

        // The reference photo: one the customer uploaded through uploadReference(), or one of
        // the photos of a product in this order (chosen in the bag). Any other link is dropped.
        $reference = $validated['reference_image'] ?? null;
        if ($reference && !$this->isUploadedReference($reference)) {
            $orderPhotos = Product::whereIn('id', array_column($items, 'product_id'))->get(['image', 'images'])
                ->flatMap(fn ($p) => array_merge([$p->image], is_array($p->images) ? $p->images : []))
                ->filter()->values()->all();
            if (!in_array($reference, $orderPhotos, true)) {
                $reference = null;
            }
        }

        $order = Order::create([
            'customer_name'   => $validated['customer_name'],
            'customer_email'  => $validated['customer_email'] ?? null,
            'customer_phone'  => $validated['customer_phone'],
            'total_amount'    => round($total, 2),
            'items'           => $items,
            'reference_image' => $reference,
            'custom_request'  => trim((string) ($validated['custom_request'] ?? '')) ?: null,
            'status'          => 'pending',
        ]);

        return response()->json(['message' => 'Order created successfully', 'order' => $order], 201);
    }

    /**
     * A reference photo a customer attaches in the bag (public, rate-limited). It is stored as
     * WebP, which also drops anything in the file that isn't image data, and the returned link
     * goes in the order and its WhatsApp message.
     */
    public function uploadReference(Request $request)
    {
        $request->validate(['image' => 'required|file|image|max:15360'], [
            'image.required' => 'Please choose a photo.',
            'image.image'    => 'That file is not a photo. Please choose a JPG, PNG or WebP image.',
            'image.max'      => 'That photo is too large (over 15 MB).',
        ]);

        $webp = MediaStorage::webpFromUpload($request->file('image')->getRealPath());
        if ($webp === null) {
            throw ValidationException::withMessages(['image' => 'That file could not be read as a photo.']);
        }

        return response()->json(['url' => MediaStorage::store($webp, 'references/', 'webp')], 201);
    }

    /** A photo a customer uploaded through uploadReference() */
    private function isUploadedReference(?string $url): bool
    {
        return is_string($url) && $url !== '' && str_starts_with($url, MediaStorage::url('references/'));
    }

    /**
     * Build one stored order line from a cart item, or return an error message.
     */
    private function priceLine(array $item): array|string
    {
        // Older carts only have "id" (e.g. 12 or "12-1728000000000"); placeholder
        // items like "fav-1" have no product behind them and are rejected.
        $productId = $item['product_id'] ?? null;
        if (!$productId && preg_match('/^\d+/', (string) ($item['id'] ?? ''), $m)) {
            $productId = (int) $m[0];
        }

        $product = $productId
            ? Product::with('attributes.values.links')->where('is_active', true)->find($productId)
            : null;
        if (!$product) {
            $title = $productId ? Product::whereKey($productId)->value('title') : null;
            return $title
                ? "\"{$title}\" is no longer available. Please remove it from your bag and try again."
                : 'Some items in your bag are no longer available. Please remove them and try again.';
        }

        $unitPrice = (float) ($product->discount_price > 0 ? $product->discount_price : $product->base_price);

        $optionsById = [];
        foreach ($product->attributes as $attribute) {
            foreach ($attribute->values as $value) {
                $optionsById[$value->id] = [$attribute, $value];
            }
        }

        $chosen = [];
        $chosenValues = [];
        $perAttribute = [];
        foreach (array_unique($item['option_ids'] ?? []) as $optionId) {
            if (!isset($optionsById[$optionId])) {
                return "The options chosen for \"{$product->title}\" have changed. Please remove it and add it to your bag again.";
            }
            [$attribute, $value] = $optionsById[$optionId];
            // A text box's value is only its hint text ("Mention here"), not a choice; older bags
            // sent it, and its "available only with" links then refused orders that chose "No"
            if ($attribute->type === 'text') {
                continue;
            }
            $perAttribute[$attribute->id][] = $value->id;
            if ($attribute->type !== 'checkbox' && count($perAttribute[$attribute->id]) > 1) {
                return "Only one \"{$attribute->name}\" can be chosen for \"{$product->title}\".";
            }
            $unitPrice += (float) $value->price_modifier;
            $chosen[] = $value->value;
            $chosenValues[] = $value;
        }

        // An option linked to options of another attribute ("available only with") can't be
        // combined with anything else chosen in that attribute
        foreach ($chosenValues as $value) {
            foreach ($value->links->groupBy('product_attribute_id') as $attributeId => $linked) {
                if (array_diff($perAttribute[$attributeId] ?? [], $linked->pluck('id')->all())) {
                    return "This combination of options isn't available for \"{$product->title}\". Please remove it and choose again.";
                }
            }
        }

        // The photo the customer had selected: one of this product's photos, or their own photo
        // uploaded through uploadReference(); otherwise the product's main photo
        $photos = array_values(array_filter(array_merge([$product->image], is_array($product->images) ? $product->images : [])));
        $picked = $item['image'] ?? null;
        $image = in_array($picked, $photos, true) || $this->isUploadedReference($picked) ? $picked : (string) ($photos[0] ?? '');
        // "Contact for details" on a festive Hidden item: no price shown, the shop quotes it
        // over WhatsApp. Only honoured for products the admin actually set to Hidden.
        $priceOnRequest = $product->is_festive_hidden && !empty($item['price_on_request']);

        $chosenAttributes = [];
        foreach ($chosenValues as $value) {
            [$attribute] = $optionsById[$value->id];
            $chosenAttributes[] = [
                'name'  => $attribute->name,
                'value' => $value->value,
            ];
        }

        // Text the customer typed (a text-box option such as names or a date, or a note). It
        // never changes the price; options that are chosen from a list come from option_ids above.
        $listAttributes = $product->attributes->where('type', '!=', 'text')->pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->all();
        foreach ($item['details'] ?? [] as $detail) {
            $name = trim((string) ($detail['name'] ?? ''));
            $value = trim((string) ($detail['value'] ?? ''));
            if ($name === '' || $value === '' || in_array(mb_strtolower($name), $listAttributes, true)) {
                continue;
            }
            // Already listed (a text box left at its starting text is also sent as a chosen option)
            foreach ($chosenAttributes as $existing) {
                if ($existing['name'] === $name && $existing['value'] === $value) {
                    continue 2;
                }
            }
            $chosenAttributes[] = ['name' => $name, 'value' => $value];
        }

        return [
            'product_id'       => $product->id,
            'product_title'    => $product->title,
            'option_ids'       => array_values(array_unique($item['option_ids'] ?? [])),
            'attributes'       => $chosenAttributes,
            'is_free_delivery' => (bool) $product->is_free_delivery,
            'title'            => $product->title . ($chosen ? ' (' . implode(', ', $chosen) . ')' : ''),
            'price'            => $priceOnRequest ? 0 : round(max(0, $unitPrice), 2),
            'price_on_request' => $priceOnRequest,
            'quantity'         => (int) $item['quantity'],
            'image'            => str_starts_with($image, 'data:') ? '' : $image,
        ];
    }

    public function show($id)
    {
        $order = Order::findOrFail($id);
        return response()->json($order);
    }

    public function update(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        // The status, the shop's own notes, or both
        $validated = $request->validate([
            'status'      => 'sometimes|required|string',
            'admin_notes' => 'sometimes|nullable|string|max:5000',
        ]);

        $order->update($validated);

        return response()->json(['message' => 'Order updated successfully', 'order' => $order]);
    }

    private const ADMIN_PHOTOS = 'order-photos/';
    private const ADMIN_PHOTO_LIMIT = 30;

    /**
     * Adds one of the shop's own photos to an order (dashboard only). Stored as WebP, which also
     * drops anything in the file that isn't image data.
     */
    public function addAdminImage(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $request->validate(['image' => 'required|file|image|max:15360'], [
            'image.required' => 'Please choose a photo.',
            'image.image'    => 'That file is not a photo. Please choose a JPG, PNG or WebP image.',
            'image.max'      => 'That photo is too large (over 15 MB).',
        ]);

        $photos = $order->admin_images ?? [];
        if (count($photos) >= self::ADMIN_PHOTO_LIMIT) {
            throw ValidationException::withMessages(['image' => 'An order can have up to ' . self::ADMIN_PHOTO_LIMIT . ' photos. Remove one to add another.']);
        }

        $webp = MediaStorage::webpFromUpload($request->file('image')->getRealPath(), 2000);
        if ($webp === null) {
            throw ValidationException::withMessages(['image' => 'That file could not be read as a photo.']);
        }

        $photos[] = MediaStorage::store($webp, self::ADMIN_PHOTOS, 'webp');
        $order->update(['admin_images' => array_values($photos)]);

        return response()->json(['message' => 'Photo added', 'order' => $order], 201);
    }

    /** Removes one of the shop's photos from an order, and deletes the file. */
    public function removeAdminImage(Request $request, $id)
    {
        $order = Order::findOrFail($id);
        $validated = $request->validate(['url' => 'required|string|max:1024']);

        $photos = $order->admin_images ?? [];
        if (!in_array($validated['url'], $photos, true)) {
            return response()->json(['message' => 'That photo is not on this order.'], 404);
        }

        $order->update(['admin_images' => array_values(array_filter($photos, fn ($url) => $url !== $validated['url']))]);
        MediaStorage::delete($validated['url'], self::ADMIN_PHOTOS);

        return response()->json(['message' => 'Photo removed', 'order' => $order]);
    }

    public function destroy($id)
    {
        $order = Order::findOrFail($id);
        $photos = $order->admin_images ?? [];
        $order->delete();
        // The shop's own photos go with the order
        foreach ($photos as $url) {
            MediaStorage::delete($url, self::ADMIN_PHOTOS);
        }

        return response()->json(['message' => 'Order deleted successfully']);
    }

    public function track(Request $request)
    {
        // Both the order ID and the phone used at checkout are required, so a
        // lookup can only ever return the caller's own order.
        $orderId = preg_replace('/[^0-9]/', '', (string) $request->input('order_id'));
        $phone = preg_replace('/[^0-9]/', '', (string) $request->input('phone'));

        if ($orderId === '' || strlen($phone) < 7) {
            return response()->json(['message' => 'Please provide your Order ID and the Phone Number used for the order.'], 422);
        }

        $order = Order::find((int) $orderId);
        $storedPhone = $order ? preg_replace('/[^0-9]/', '', $order->customer_phone) : '';

        // Compare the last 10 digits so "+91 98765 43210" matches "9876543210"
        if (!$order || substr($storedPhone, -10) !== substr($phone, -10)) {
            return response()->json(['message' => 'No order found for this Order ID and Phone Number.'], 404);
        }

        return response()->json([[
            'id' => $order->id,
            'customer_name' => $order->customer_name,
            'status' => $order->status,
            'total_amount' => $order->total_amount,
            'created_at' => $order->created_at,
            'items' => collect($order->items ?? [])->map(fn ($item) => [
                'title' => $item['title'] ?? '',
                'quantity' => $item['quantity'] ?? 1,
                'price' => $item['price'] ?? 0,
                'price_on_request' => $item['price_on_request'] ?? false,
            ])->values(),
        ]]);
    }
}
