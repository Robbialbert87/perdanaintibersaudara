<?php

namespace App\Http\Controllers;

use App\Helpers\QRCodeHelper;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $query = Invoice::with('customer', 'items');

        if ($request->has('search')) {
            $search = str_replace(['%', '_'], ['\\%', '\\_'], $request->get('search'));
            $query->where('nomor_invoice', 'like', "%{$search}%")
                ->orWhereHas('items', function ($q) use ($search) {
                    $q->where('deskripsi', 'like', "%{$search}%")
                      ->orWhere('nama_item', 'like', "%{$search}%");
                })
                ->orWhereHas('customer', function ($q) use ($search) {
                    $q->where('nama_instansi', 'like', "%{$search}%");
                });
        }

        $invoices = $query->latest()->paginate(10);

        return view('admin.invoices.index', compact('invoices'));
    }

    public function create()
    {
        $customers = Customer::orderBy('nama_instansi')->get();
        $products = Product::orderBy('name')->get();
        $services = Service::orderBy('title')->get();

        return view('admin.invoices.create', compact('customers', 'products', 'services'));
    }

    public function preview(Request $request)
    {
        $request->validate([
            'tanggal' => 'required|date',
            'customer_id' => 'required|exists:customers,id',
            'catatan' => 'nullable|string',
            'kata_penutup' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.group_no' => 'nullable|integer',
            'items.*.nama_item' => 'nullable|string|max:255',
            'items.*.deskripsi' => 'required|string',
            'items.*.tanggal_kegiatan' => 'nullable|date',
            'items.*.volume' => 'required|string|max:255',
            'items.*.satuan' => 'nullable|string|max:50',
            'items.*.harga_satuan' => 'required',
            'items.*.subtotal' => 'nullable',
        ]);

        $customer = Customer::find($request->customer_id);
        $items = $request->items;
        $total = 0;
        foreach ($items as &$item) {
            $harga = (float) str_replace(['.', ','], ['', '.'], $item['harga_satuan']);
            $volume = (float) $item['volume'];
            $subtotal = $volume * $harga;
            $item['harga_satuan'] = $harga;
            $item['subtotal'] = $subtotal;
            $total += $subtotal;
        }

        $html = view('admin.invoices._preview', [
            'tanggal' => $request->tanggal,
            'customer' => $customer,
            'customer_name' => $customer->nama_instansi ?? '',
            'items' => $items,
            'total' => $total,
            'catatan' => $request->catatan ?? '',
            'kata_penutup' => $request->kata_penutup ?? '',
            'ppn_active' => $request->boolean('ppn_active'),
        ])->render();

        return response()->json([
            'html' => $html,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'tanggal' => 'required|date',
            'customer_id' => 'required|exists:customers,id',
            'catatan' => 'nullable|string',
            'kata_penutup' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.group_no' => 'nullable|integer',
            'items.*.nama_item' => 'nullable|string|max:255',
            'items.*.deskripsi' => 'required|string',
            'items.*.tanggal_kegiatan' => 'nullable|date',
            'items.*.volume' => 'required|string|max:255',
            'items.*.satuan' => 'nullable|string|max:50',
            'items.*.harga_satuan' => 'required',
            'items.*.subtotal' => 'nullable',
        ]);

        $total = 0;
        $itemsData = [];
        foreach ($request->items as $item) {
            $harga = (float) str_replace(['.', ','], ['', '.'], $item['harga_satuan']);
            $subtotal = $this->hitungSubtotal($item, $harga);
            $total += $subtotal;

            $namaItem = ! empty($item['nama_item']) ? $item['nama_item'] : null;

            $itemsData[] = [
                'group_no' => !empty($item['group_no']) ? intval($item['group_no']) : 1,
                'nama_item' => $namaItem,
                'deskripsi' => $item['deskripsi'],
                'tanggal_kegiatan' => $item['tanggal_kegiatan'] ?? null,
                'volume' => $item['volume'],
                'satuan' => $item['satuan'] ?? null,
                'harga_satuan' => $harga,
                'subtotal' => $subtotal,
            ];
        }

        $invoice = DB::transaction(function () use ($request, $itemsData, $total) {
            $nomorInvoice = $this->generateNomorInvoice($request->tanggal);

            $invoice = Invoice::create([
                'nomor_invoice' => $nomorInvoice,
                'tanggal' => $request->tanggal,
                'customer_id' => $request->customer_id,
                'catatan' => $request->filled('catatan') ? trim($request->catatan) : null,
                'kata_penutup' => $request->kata_penutup,
                'ppn_active' => $request->boolean('ppn_active'),
                'status' => 'draft',
                'total' => 0,
            ]);

            foreach ($itemsData as $item) {
                $invoice->items()->create($item);
            }

            $invoice->update(['total' => $total]);

            return $invoice;
        });

        return redirect()->route('invoices.show', $invoice->id)->with('success', 'Invoice berhasil dibuat');
    }

    public function show(string $id)
    {
        $invoice = Invoice::with(['customer', 'items.product'])->findOrFail($id);

        return view('admin.invoices.show', compact('invoice'));
    }

    public function edit(string $id)
    {
        $invoice = Invoice::with('items')->findOrFail($id);
        $customers = Customer::orderBy('nama_instansi')->get();
        $products = Product::orderBy('name')->get();
        $services = Service::orderBy('title')->get();

        return view('admin.invoices.edit', compact('invoice', 'customers', 'products', 'services'));
    }

    public function update(Request $request, string $id)
    {
        $invoice = Invoice::findOrFail($id);

        $nomorInput = trim((string) $request->input('nomor_invoice', ''));
        $nomorBerubah = $nomorInput !== '' && $nomorInput !== $invoice->nomor_invoice;

        $rules = [
            'tanggal' => 'required|date',
            'nomor_invoice' => 'required|string|max:255',
            'customer_id' => 'required|exists:customers,id',
            'catatan' => 'nullable|string',
            'kata_penutup' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.group_no' => 'nullable|integer',
            'items.*.nama_item' => 'nullable|string|max:255',
            'items.*.deskripsi' => 'required|string',
            'items.*.tanggal_kegiatan' => 'nullable|date',
            'items.*.volume' => 'required|string|max:255',
            'items.*.satuan' => 'nullable|string|max:50',
            'items.*.harga_satuan' => 'required',
            'items.*.subtotal' => 'nullable',
        ];

        if ($nomorBerubah) {
            $rules['nomor_invoice'] = [
                'required',
                'string',
                'max:255',
                Rule::unique('invoices', 'nomor_invoice')->ignore($invoice->id),
            ];
        }

        $request->validate($rules);

        $total = 0;
        $itemsData = [];
        foreach ($request->items as $item) {
            $harga = (float) str_replace(['.', ','], ['', '.'], $item['harga_satuan']);
            $subtotal = $this->hitungSubtotal($item, $harga);
            $total += $subtotal;

            $namaItem = ! empty($item['nama_item']) ? $item['nama_item'] : null;

            $itemsData[] = [
                'group_no' => !empty($item['group_no']) ? intval($item['group_no']) : 1,
                'nama_item' => $namaItem,
                'deskripsi' => $item['deskripsi'],
                'tanggal_kegiatan' => $item['tanggal_kegiatan'] ?? null,
                'volume' => $item['volume'],
                'satuan' => $item['satuan'] ?? null,
                'harga_satuan' => $harga,
                'subtotal' => $subtotal,
            ];
        }

        $dataUpdate = [
            'tanggal' => $request->tanggal,
            'customer_id' => $request->customer_id,
            'catatan' => $request->filled('catatan') ? trim($request->catatan) : null,
            'kata_penutup' => $request->kata_penutup,
            'ppn_active' => $request->boolean('ppn_active'),
        ];

        if ($nomorBerubah) {
            $dataUpdate['nomor_invoice'] = $nomorInput;
        } elseif ($request->tanggal !== $invoice->tanggal->format('Y-m-d')) {
            $dataUpdate['nomor_invoice'] = $this->generateNomorInvoice($request->tanggal, $invoice->id);
        }

        DB::transaction(function () use ($request, $invoice, $itemsData, $total, $dataUpdate) {
            $invoice->update($dataUpdate);

            $invoice->items()->delete();

            foreach ($itemsData as $item) {
                $invoice->items()->create($item);
            }

            $invoice->update(['total' => $total]);
        });

        return response()->json(['success' => true, 'redirect' => route('invoices.show', $invoice->id)]);
    }

    public function aiGenerate(Request $request)
    {
        $request->validate([
            'prompt' => 'required|string',
            'provider' => 'nullable|string|in:gemini,openrouter',
        ]);

        $provider = $request->provider ?? config('services.ai.provider', 'gemini');

        $customerNames = Customer::pluck('nama_instansi')->toArray();
        $customerList = implode(', ', array_map(fn($n) => '"' . $n . '"', $customerNames));

        $systemPrompt = <<<PROMPT
Anda adalah asisten yang membantu mengisi form invoice.
Dari teks berikut, ekstrak informasi customer, item (nama_item, deskripsi, tanggal_kegiatan, volume, satuan, harga_satuan), dan catatan.
catatan hanya diisi jika user secara eksplisit menyebutkan catatan atau keterangan tambahan.
Tanggal kegiatan dimasukkan ke tanggal_kegiatan, BUKAN ke catatan.
Kembalikan HANYA JSON tanpa markdown atau teks lain.

PENTING untuk customer_name:
Daftar customer yang tersedia di database: [$customerList]
Pilih nama customer yang PALING COCOK dari daftar di atas berdasarkan kemiripan huruf/suku kata.
Contoh: jika user menulis "askot" dan di daftar ada "Ascott", maka pilih "Ascott".
Jika tidak ada yang cocok sama sekali, gunakan nama dari teks user.

Format JSON:
{
  "customer_name": "nama instansi paling cocok dari daftar atau kosong",
  "items": [
    {
      "nama_item": "nama item",
      "deskripsi": "deskripsi",
      "tanggal_kegiatan": "tanggal jika disebutkan atau kosong",
      "volume": "1",
      "satuan": "Unit",
      "harga_satuan": 0
    }
  ],
  "catatan": ""
}

Contoh 1:
Input: "MCU 50 orang harga 100.000 untuk RSUD Sultan Thaha"
Output: {"customer_name":"RSUD Sultan Thaha","items":[{"nama_item":"","deskripsi":"Medical Check Up 50 orang","tanggal_kegiatan":"","volume":"50","satuan":"Orang","harga_satuan":100000}],"catatan":""}

Contoh 2:
Input: "Service X-Ray 1 unit @5.000.000 untuk RSUD Ahmad, tanggal 20 Juni 2026, catatan Harga sudah termasuk transport"
Output: {"customer_name":"RSUD Ahmad","items":[{"nama_item":"Service X-Ray","deskripsi":"Service X-Ray 1 unit","tanggal_kegiatan":"20 Juni 2026","volume":"1","satuan":"Unit","harga_satuan":5000000}],"catatan":"Harga sudah termasuk transport"}
PROMPT;

        $text = match ($provider) {
            'openrouter' => $this->callOpenRouter($systemPrompt, $request->prompt),
            default => $this->callGemini($systemPrompt, $request->prompt),
        };

        if ($text instanceof \Illuminate\Http\JsonResponse) return $text;

        $text = trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text));
        $data = json_decode($text, true);
        if (!$data || !isset($data['items'])) {
            return response()->json(['error' => 'AI tidak dapat memahami prompt. Coba lebih detail.'], 422);
        }

        // Cari customer (fuzzy search)
        $customer = null;
        $foundCustomers = collect();
        if (!empty($data['customer_name'])) {
            $searchName = $data['customer_name'];

            // 1. Exact match
            $foundCustomers = Customer::where('nama_instansi', $searchName)->get();

            // 2. Case-insensitive LIKE
            if ($foundCustomers->isEmpty()) {
                $foundCustomers = Customer::whereRaw('LOWER(nama_instansi) LIKE ?', ['%' . strtolower($searchName) . '%'])->get();
            }

            // 3. SOUNDEX (kemiripan bunyi: askot ≈ ascott)
            if ($foundCustomers->isEmpty()) {
                $foundCustomers = Customer::whereRaw('SOUNDEX(nama_instansi) = SOUNDEX(?)', [$searchName])->get();
            }

            // 4. Multi-kata: pecah input, cari yang paling banyak cocok
            if ($foundCustomers->isEmpty()) {
                $words = array_filter(explode(' ', strtolower($searchName)));
                if (count($words) > 0) {
                    $foundCustomers = Customer::where(function ($q) use ($words) {
                        foreach ($words as $word) {
                            $q->orWhereRaw('LOWER(nama_instansi) LIKE ?', ['%' . $word . '%']);
                        }
                    })->get();
                }
            }

            $customer = $foundCustomers->first();
        }

        // Hitung total & konversi tanggal_kegiatan
        $total = 0;
        foreach ($data['items'] as &$item) {
            $harga = (float) ($item['harga_satuan'] ?? 0);
            $volume = (float) ($item['volume'] ?? 1);
            $subtotal = $volume * $harga;
            $item['subtotal'] = $subtotal;
            $total += $subtotal;
            $item['tanggal_kegiatan'] = $this->convertIndonesianDate($item['tanggal_kegiatan'] ?? '');
        }

        $previewData = [
            'tanggal' => now()->format('Y-m-d'),
            'customer' => $customer,
            'customer_name' => $data['customer_name'] ?? '',
            'foundCustomers' => $foundCustomers,
            'items' => $data['items'],
            'total' => $total,
            'catatan' => $data['catatan'] ?? '',
        ];

        $html = view('admin.invoices._preview', $previewData)->render();

        return response()->json([
            'html' => $html,
            'data' => [
                'customer_id' => $customer?->id,
                'customer_name' => $data['customer_name'] ?? '',
                'items' => $data['items'],
                'total' => $total,
                'catatan' => $data['catatan'] ?? '',
            ],
        ]);
    }

    public function aiStore(Request $request)
    {
        try {
            $request->validate([
                'customer_id' => 'required|exists:customers,id',
                'items' => 'required|array|min:1',
                'items.*.group_no' => 'nullable|integer',
                'items.*.nama_item' => 'nullable|string|max:255',
                'items.*.deskripsi' => 'required|string',
                'items.*.volume' => 'required|string|max:255',
                'items.*.satuan' => 'nullable|string|max:50',
                'items.*.harga_satuan' => 'required',
                'items.*.subtotal' => 'required',
                'catatan' => 'nullable|string',
                'kata_penutup' => 'nullable|string',
            ]);

            $total = 0;
            $itemsData = [];
            foreach ($request->items as $item) {
                $harga = (float) str_replace(['.', ','], ['', '.'], $item['harga_satuan']);
                $subtotal = (float) str_replace(['.', ','], ['', '.'], $item['subtotal']);
                $total += $subtotal;

                $namaItem = !empty($item['nama_item']) ? $item['nama_item'] : null;

                $itemsData[] = [
                    'group_no' => !empty($item['group_no']) ? intval($item['group_no']) : 1,
                    'nama_item' => $namaItem,
                    'deskripsi' => $item['deskripsi'],
                    'tanggal_kegiatan' => $this->convertIndonesianDate($item['tanggal_kegiatan'] ?? ''),
                    'volume' => $item['volume'],
                    'satuan' => $item['satuan'] ?? null,
                    'harga_satuan' => $harga,
                    'subtotal' => $subtotal,
                ];
            }

            $invoice = DB::transaction(function () use ($request, $itemsData, $total) {
                $tanggal = now()->format('Y-m-d');
                $nomorInvoice = $this->generateNomorInvoice($tanggal);

                $invoice = Invoice::create([
                    'nomor_invoice' => $nomorInvoice,
                    'tanggal' => $tanggal,
                    'customer_id' => $request->customer_id,
                'catatan' => $request->filled('catatan') ? trim($request->catatan) : null,
                'kata_penutup' => $request->kata_penutup,
                'status' => 'draft',
                'total' => 0,
            ]);

            foreach ($itemsData as $item) {
                $invoice->items()->create($item);
                }

                $invoice->update(['total' => $total]);

                return $invoice;
            });

        return response()->json([
                'success' => true,
                'redirect' => route('invoices.show', $invoice->id),
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal menyimpan: ' . $e->getMessage()], 500);
        }
    }

    public function aiStoreDraft(Request $request)
    {
        try {
            $request->validate([
                'customer_id' => 'required|exists:customers,id',
                'items' => 'required|array|min:1',
                'items.*.group_no' => 'nullable|integer',
                'items.*.nama_item' => 'nullable|string|max:255',
                'items.*.deskripsi' => 'required|string',
                'items.*.volume' => 'required|string|max:255',
                'items.*.satuan' => 'nullable|string|max:50',
                'items.*.harga_satuan' => 'required',
                'items.*.subtotal' => 'required',
                'catatan' => 'nullable|string',
                'kata_penutup' => 'nullable|string',
            ]);

            $total = 0;
            $itemsData = [];
            foreach ($request->items as $item) {
                $harga = (float) str_replace(['.', ','], ['', '.'], $item['harga_satuan']);
                $subtotal = (float) str_replace(['.', ','], ['', '.'], $item['subtotal']);
                $total += $subtotal;

                $namaItem = !empty($item['nama_item']) ? $item['nama_item'] : null;

                $itemsData[] = [
                    'group_no' => !empty($item['group_no']) ? intval($item['group_no']) : 1,
                    'nama_item' => $namaItem,
                    'deskripsi' => $item['deskripsi'],
                    'tanggal_kegiatan' => $this->convertIndonesianDate($item['tanggal_kegiatan'] ?? ''),
                    'volume' => $item['volume'],
                    'satuan' => $item['satuan'] ?? null,
                    'harga_satuan' => $harga,
                    'subtotal' => $subtotal,
                ];
            }

            $invoice = DB::transaction(function () use ($request, $itemsData, $total) {
                $tanggal = now()->format('Y-m-d');
                $nomorInvoice = $this->generateNomorInvoice($tanggal);

                $invoice = Invoice::create([
                    'nomor_invoice' => $nomorInvoice,
                    'tanggal' => $tanggal,
                    'customer_id' => $request->customer_id,
                    'catatan' => $request->filled('catatan') ? trim($request->catatan) : null,
                    'kata_penutup' => $request->kata_penutup,
                    'status' => 'draft',
                    'total' => 0,
                ]);

                foreach ($itemsData as $item) {
                    $invoice->items()->create($item);
                }

                $invoice->update(['total' => $total]);

                return $invoice;
            });

            return response()->json([
                'success' => true,
                'redirect' => route('invoices.edit', $invoice->id),
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal menyimpan draft: ' . $e->getMessage()], 500);
        }
    }

    public function destroy(string $id)
    {
        if (! auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized action.');
        }

        $invoice = Invoice::findOrFail($id);
        $invoice->delete();

        return redirect()->route('invoices.index')->with('success', 'Invoice berhasil dihapus.');
    }

    public function exportPdf(string $id)
    {
        $invoice = Invoice::with(['customer', 'items'])->findOrFail($id);

        if (empty($invoice->verify_token)) {
            $invoice->update(['verify_token' => (string) Str::uuid()]);
            $invoice->refresh();
        }

        $verifyUrl = route('verify.invoice', $invoice->verify_token);
        $qrCode = QRCodeHelper::generate($verifyUrl, 200);

        $pdf = app('dompdf.wrapper')->loadView('admin.invoices.pdf', compact('invoice', 'qrCode'))
            ->setPaper([0, 0, 595.28, 935.43], 'portrait');

        $filename = 'Invoice_'.str_replace('/', '_', $invoice->nomor_invoice).'.pdf';

        return $pdf->download($filename);
    }

    public function markAsPaid(Request $request, string $id)
    {
        $invoice = Invoice::findOrFail($id);

        $request->validate([
            'tanggal_bayar' => 'required|date',
            'bukti_bayar' => 'required|file|mimes:jpg,jpeg,png,pdf|max:2048',
        ]);

        $path = $request->file('bukti_bayar')->store('bukti_bayar', 'public');

        $invoice->update([
            'status' => 'dibayar',
            'tanggal_bayar' => $request->tanggal_bayar,
            'bukti_bayar' => $path,
        ]);

        return redirect()->route('invoices.index')->with('success', 'Invoice berhasil ditandai sebagai Lunas.');
    }

    private function generateNomorInvoice(string $tanggal, ?int $exceptId = null): string
    {
        $month = (int) date('n', strtotime($tanggal));
        $year = date('Y', strtotime($tanggal));
        $romans = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        $lastInvoice = Invoice::whereYear('tanggal', $year)
            ->whereMonth('tanggal', $month)
            ->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))
            ->orderBy('id', 'desc')
            ->first();

        $nextNumber = $month * 100 + 1;
        if ($lastInvoice && $lastInvoice->nomor_invoice) {
            $parts = explode('/', $lastInvoice->nomor_invoice);
            $nextNumber = max($nextNumber, (int) $parts[0] + 1);
        }

        while (true) {
            $nomorInvoice = sprintf('%03d/INV/PIB-JMB/%s/%s', $nextNumber, $romans[$month - 1], $year);
            $terpakai = Invoice::where('nomor_invoice', $nomorInvoice)
                ->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))
                ->exists();

            if (! $terpakai) {
                return $nomorInvoice;
            }

            $nextNumber++;
        }
    }

    private function callGemini($systemPrompt, $userPrompt)
    {
        $apiKey = config('services.gemini.api_key');
        if (!$apiKey) {
            return response()->json(['error' => 'Fitur AI (Gemini) belum aktif. Hubungi admin untuk mengatur GEMINI_API_KEY.'], 500);
        }

        try {
            $response = Http::timeout(30)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-lite:generateContent?key={$apiKey}",
                [
                    'contents' => [
                        ['parts' => [['text' => $systemPrompt . "\nInput: " . $userPrompt . "\nOutput:"]],
                    ]]
                ]
            );
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal terhubung ke server AI Gemini. Periksa koneksi internet.'], 500);
        }

        if (!$response->successful()) {
            $status = $response->status();
            $msg = match ($status) {
                429 => 'AI Gemini sedang sibuk. Tunggu 1-2 menit, lalu coba lagi.',
                503 => 'Server AI Gemini sedang sibuk. Coba lagi nanti.',
                400 => 'Prompt tidak dikenali. Coba tulis ulang dengan lebih jelas.',
                403 => 'Akses AI Gemini ditolak. Periksa GEMINI_API_KEY atau hubungi admin.',
                default => 'Gagal memproses AI Gemini (kode ' . $status . '). Coba lagi.',
            };
            return response()->json(['error' => $msg], 500);
        }

        $body = $response->json();
        return $body['candidates'][0]['content']['parts'][0]['text'] ?? '{}';
    }

    private function callOpenRouter($systemPrompt, $userPrompt)
    {
        $apiKey = config('services.openrouter.api_key');
        if (!$apiKey) {
            return response()->json(['error' => 'Fitur AI (OpenRouter) belum aktif. Atur OPENROUTER_API_KEY di .env.'], 500);
        }

        $model = config('services.openrouter.model', 'google/gemini-2.5-flash-lite');

        try {
            $response = Http::timeout(30)->withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->post('https://openrouter.ai/api/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'response_format' => ['type' => 'json_object'],
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Gagal terhubung ke server AI OpenRouter. Periksa koneksi internet.'], 500);
        }

        if (!$response->successful()) {
            $status = $response->status();
            $body = $response->json();
            $errMsg = $body['error']['message'] ?? '';
            $msg = match (true) {
                $status === 401 || $status === 403 => 'Akses AI OpenRouter ditolak. Periksa OPENROUTER_API_KEY.',
                $status === 429 => 'AI OpenRouter sedang sibuk. Tunggu 1-2 menit, lalu coba lagi.',
                $status === 402 => 'Saldo OpenRouter habis. Isi ulang akun OpenRouter Anda.',
                !empty($errMsg) => 'OpenRouter error: ' . $errMsg,
                default => 'Gagal memproses AI OpenRouter (kode ' . $status . '). Coba lagi.',
            };
            return response()->json(['error' => $msg], 500);
        }

        $body = $response->json();
        return $body['choices'][0]['message']['content'] ?? '{}';
    }

    /**
     * Subtotal item = volume x harga satuan.
     * Nilai dari form dipakai bila tersedia, jika tidak / 0 dihitung ulang di server
     * supaya total tetap benar walau field subtotal tidak terkirim.
     */
    private function hitungSubtotal(array $item, float $harga): float
    {
        $subtotal = isset($item['subtotal']) && $item['subtotal'] !== ''
            ? (float) str_replace(['.', ','], ['', '.'], $item['subtotal'])
            : 0.0;

        if ($subtotal > 0) {
            return $subtotal;
        }

        $volume = (float) str_replace(',', '.', (string) ($item['volume'] ?? 0));

        return $volume * $harga;
    }

    private function convertIndonesianDate($value)
    {
        if (empty($value)) return null;

        $value = trim($value);

        // Already Y-m-d
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return $value;

        // Already Y-m-d from Carbon
        if (preg_match('/^\d{4}-\d{2}-\d{2} /', $value)) return substr($value, 0, 10);

        $months = [
            'januari' => '01', 'februari' => '02', 'maret' => '03', 'april' => '04',
            'mei' => '05', 'juni' => '06', 'juli' => '07', 'agustus' => '08',
            'september' => '09', 'oktober' => '10', 'november' => '11', 'desember' => '12',
        ];

        // "1 Juni 2026" or "Juni 2026"
        if (preg_match('/^(\d+)\s+(\S+)\s+(\d{4})$/', $value, $m)) {
            $day = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            $month = $months[strtolower($m[2])] ?? null;
            return $month ? "{$m[3]}-{$month}-{$day}" : null;
        }
        if (preg_match('/^(\S+)\s+(\d{4})$/', $value, $m)) {
            $month = $months[strtolower($m[1])] ?? null;
            return $month ? "{$m[2]}-{$month}-01" : null;
        }

        return null;
    }
}
