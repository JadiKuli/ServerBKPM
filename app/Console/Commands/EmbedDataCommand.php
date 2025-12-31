<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class EmbedDataCommand extends Command
{
    protected $signature = 'kbli:embed';
    protected $description = 'Generate vector embeddings untuk data KBLI yang masih kosong';

    public function handle()
    {
        $data = DB::table('kbli_data')->whereNull('vectorize')->get();
        $this->info("Ditemukan " . $data->count() . " data untuk diproses.");

        $apiKey = env('GEMINI_API_KEY');
        $url = "https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent?key={$apiKey}";

        foreach ($data as $index => $row) {
            $textToEmbed = "Kode: {$row->kode_kbli}. Judul: {$row->judul_kbli}. Detail: {$row->document}";

            try {
                $response = Http::post($url, [
                    'model' => 'models/text-embedding-004',
                    'content' => [
                        'parts' => [
                            ['text' => $textToEmbed]
                        ]
                    ]
                ]);

                if ($response->failed()) {
                    $this->error("Gagal no {$row->no}: " . $response->body());
                    continue;
                }

                $vectorValues = $response->json()['embedding']['values'];
                $vectorString = '[' . implode(',', $vectorValues) . ']';

                DB::table('kbli_data')
                    ->where('no', $row->no) 
                    ->update(['vectorize' => $vectorString]);

                $this->info("Berhasil memproses baris ke-" . ($index + 1));

                sleep(1); 

            } catch (\Exception $e) {
                $this->error("Error: " . $e->getMessage());
            }
        }

        $this->info("Selesai!");
    }
}