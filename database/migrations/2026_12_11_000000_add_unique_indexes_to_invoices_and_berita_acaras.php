<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $this->normalizeDuplicateVerifyTokens();
        $this->normalizeDuplicateInvoiceNumbers();

        Schema::table('berita_acaras', function (Blueprint $table) {
            $table->unique('verify_token', 'berita_acaras_verify_token_unique');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->unique('nomor_invoice', 'invoices_nomor_invoice_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique('invoices_nomor_invoice_unique');
        });

        Schema::table('berita_acaras', function (Blueprint $table) {
            $table->dropUnique('berita_acaras_verify_token_unique');
        });
    }

    /**
     * Pastikan token verifikasi berita acara tetap unik sebelum indeks dibuat.
     */
    private function normalizeDuplicateVerifyTokens(): void
    {
        $duplicates = DB::table('berita_acaras')
            ->select('id', 'verify_token')
            ->whereNotNull('verify_token')
            ->orderBy('id')
            ->get()
            ->groupBy('verify_token')
            ->filter(fn ($rows) => $rows->count() > 1);

        foreach ($duplicates as $rows) {
            foreach ($rows->skip(1) as $row) {
                DB::table('berita_acaras')
                    ->where('id', $row->id)
                    ->update(['verify_token' => (string) Str::uuid()]);
            }
        }
    }

    /**
     * Nomor invoice yang terlanjur ganda diberi akhiran id agar tetap unik.
     */
    private function normalizeDuplicateInvoiceNumbers(): void
    {
        $duplicates = DB::table('invoices')
            ->select('id', 'nomor_invoice')
            ->orderBy('id')
            ->get()
            ->groupBy('nomor_invoice')
            ->filter(fn ($rows) => $rows->count() > 1);

        foreach ($duplicates as $number => $rows) {
            foreach ($rows->skip(1) as $row) {
                DB::table('invoices')
                    ->where('id', $row->id)
                    ->update(['nomor_invoice' => $number.'-'.$row->id]);
            }
        }
    }
};
