<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    /**
     * Initier un paiement
     * Méthodes supportées: cinetpay | orange_money | mtn_money | moov_money | wave
     */
    public function initiate(Request $request)
    {
        $validated = $request->validate([
            'article_id'     => 'required|exists:articles,id',
            'quantity'       => 'required|integer|min:1',
            'payment_method' => 'required|in:cinetpay,orange_money,mtn_money,moov_money,wave',
            'phone'          => 'required_unless:payment_method,cinetpay|string|max:20',
        ]);

        $article = Article::findOrFail($validated['article_id']);

        if ($article->stock < $validated['quantity']) {
            return response()->json(['message' => 'Stock insuffisant'], 422);
        }

        $total      = $article->price * $validated['quantity'];
        $reference  = 'SO-' . strtoupper(Str::random(10));

        $order = Order::create([
            'user_id'        => $request->user()->id,
            'article_id'     => $article->id,
            'quantity'       => $validated['quantity'],
            'total_amount'   => $total,
            'reference'      => $reference,
            'payment_method' => $validated['payment_method'],
            'status'         => 'pending',
        ]);

        // Route vers le bon provider
        $result = match($validated['payment_method']) {
            'cinetpay'     => $this->initCinetPay($order, $request->user()),
            'orange_money' => $this->initOrangeMoney($order, $validated['phone']),
            'mtn_money'    => $this->initMtnMoney($order, $validated['phone']),
            'moov_money'   => $this->initMoovMoney($order, $validated['phone']),
            'wave'         => $this->initWave($order, $validated['phone']),
        };

        return response()->json($result);
    }

    // ─── CinetPay (carte bancaire + mobile) ───────────────────────────────────
    private function initCinetPay(Order $order, $user): array
    {
        $response = Http::post('https://api-checkout.cinetpay.com/v2/payment', [
            'apikey'          => config('services.cinetpay.api_key'),
            'site_id'         => config('services.cinetpay.site_id'),
            'transaction_id'  => $order->reference,
            'amount'          => $order->total_amount,
            'currency'        => 'XOF',
            'description'     => 'Commande Succès One #' . $order->reference,
            'notify_url'      => route('payment.callback'),
            'return_url'      => config('app.frontend_url') . '/order/' . $order->id,
            'customer_name'   => $user->name,
            'customer_email'  => $user->email,
            'customer_phone_number' => $user->phone,
            'customer_address'      => 'Côte d\'Ivoire',
            'customer_city'         => 'Abidjan',
            'customer_country'      => 'CI',
        ]);

        $data = $response->json();

        if ($data['code'] === '201') {
            $order->update(['payment_url' => $data['data']['payment_url']]);
            return [
                'method'      => 'cinetpay',
                'payment_url' => $data['data']['payment_url'],
                'order_id'    => $order->id,
                'reference'   => $order->reference,
            ];
        }

        $order->update(['status' => 'failed']);
        return ['error' => 'Echec initialisation paiement CinetPay'];
    }

    // ─── Orange Money CI ──────────────────────────────────────────────────────
    private function initOrangeMoney(Order $order, string $phone): array
    {
        // Orange Money CI API (OMA-CI)
        $accessToken = $this->getOrangeToken();

        $response = Http::withToken($accessToken)
            ->post(config('services.orange_money.base_url') . '/webpayment', [
                'merchant_key' => config('services.orange_money.merchant_key'),
                'currency'     => 'OUV',
                'order_id'     => $order->reference,
                'amount'       => $order->total_amount,
                'return_url'   => config('app.frontend_url') . '/order/' . $order->id,
                'cancel_url'   => config('app.frontend_url') . '/payment/cancel',
                'notif_url'    => route('payment.callback'),
                'lang'         => 'fr',
                'reference'    => $order->reference,
            ]);

        $data = $response->json();

        if (isset($data['payment_url'])) {
            $order->update(['payment_url' => $data['payment_url']]);
            return [
                'method'      => 'orange_money',
                'payment_url' => $data['payment_url'],
                'order_id'    => $order->id,
                'reference'   => $order->reference,
            ];
        }

        $order->update(['status' => 'failed']);
        return ['error' => 'Echec initialisation Orange Money'];
    }

    // ─── MTN Money CI ─────────────────────────────────────────────────────────
    private function initMtnMoney(Order $order, string $phone): array
    {
        // MTN MoMo API
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . config('services.mtn.api_key'),
            'X-Reference-Id' => $order->reference,
            'X-Target-Environment' => config('services.mtn.environment'),
        ])->post(config('services.mtn.base_url') . '/collection/v1_0/requesttopay', [
            'amount'   => (string) $order->total_amount,
            'currency' => 'XOF',
            'externalId' => $order->reference,
            'payer' => [
                'partyIdType' => 'MSISDN',
                'partyId'     => $phone,
            ],
            'payerMessage' => 'Commande Succès One',
            'payeeNote'    => $order->reference,
        ]);

        if ($response->status() === 202) {
            return [
                'method'    => 'mtn_money',
                'message'   => 'Vérifiez votre téléphone MTN pour confirmer le paiement',
                'order_id'  => $order->id,
                'reference' => $order->reference,
            ];
        }

        $order->update(['status' => 'failed']);
        return ['error' => 'Echec initialisation MTN Money'];
    }

    // ─── Moov Money CI ────────────────────────────────────────────────────────
    private function initMoovMoney(Order $order, string $phone): array
    {
        // Placeholder – adapter selon SDK Moov Africa
        return [
            'method'    => 'moov_money',
            'message'   => 'Vérifiez votre téléphone Moov pour confirmer le paiement',
            'order_id'  => $order->id,
            'reference' => $order->reference,
        ];
    }

    // ─── Wave CI ──────────────────────────────────────────────────────────────
    private function initWave(Order $order, string $phone): array
    {
        $response = Http::withToken(config('services.wave.secret_key'))
            ->post('https://api.wave.com/v1/checkout/sessions', [
                'amount'   => (string) $order->total_amount,
                'currency' => 'XOF',
                'error_url'   => config('app.frontend_url') . '/payment/cancel',
                'success_url' => config('app.frontend_url') . '/order/' . $order->id,
                'client_reference' => $order->reference,
            ]);

        $data = $response->json();

        if (isset($data['wave_launch_url'])) {
            $order->update(['payment_url' => $data['wave_launch_url']]);
            return [
                'method'      => 'wave',
                'payment_url' => $data['wave_launch_url'],
                'order_id'    => $order->id,
                'reference'   => $order->reference,
            ];
        }

        $order->update(['status' => 'failed']);
        return ['error' => 'Echec initialisation Wave'];
    }

    /**
     * Callback webhook de paiement
     */
    public function callback(Request $request)
    {
        Log::info('Payment callback', $request->all());

        $reference = $request->input('transaction_id') 
                  ?? $request->input('order_id') 
                  ?? $request->input('client_reference');

        $order = Order::where('reference', $reference)->first();

        if (!$order) {
            return response()->json(['message' => 'Commande introuvable'], 404);
        }

        $status = $this->resolveStatus($request);

        if ($status === 'completed') {
            $order->update(['status' => 'completed']);
            // Décrémenter le stock
            $order->article->decrement('stock', $order->quantity);
        } elseif ($status === 'failed') {
            $order->update(['status' => 'failed']);
        }

        return response()->json(['message' => 'OK']);
    }

    private function resolveStatus(Request $request): string
    {
        // CinetPay
        if ($request->has('cpm_result') && $request->cpm_result === '00') return 'completed';
        // Generic
        if (in_array($request->input('status'), ['SUCCESS', 'SUCCESSFUL', 'success'])) return 'completed';
        return 'failed';
    }

    private function getOrangeToken(): string
    {
        $response = Http::asForm()->post(
            config('services.orange_money.token_url'),
            ['grant_type' => 'client_credentials']
        )->withBasicAuth(
            config('services.orange_money.client_id'),
            config('services.orange_money.client_secret')
        );

        return $response->json('access_token');
    }

    public function userOrders(Request $request)
    {
        $orders = $request->user()->orders()->with('article')->latest()->paginate(10);
        return response()->json($orders);
    }

    public function showOrder(Request $request, Order $order)
    {
        abort_if($order->user_id !== $request->user()->id, 403);
        return response()->json($order->load('article'));
    }
}