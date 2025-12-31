<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class EmbedRdtrCommand extends Command
{
    protected $signature = 'rdtr:embed';
    protected $description = 'Generate vector embeddings untuk data RDTR yang masih kosong';

    public function handle()
    {
        $data = DB::table('rdtr')->whereNull('vectorize')->get();
        $this->info("Ditemukan " . $data->count() . " data untuk diproses.");

        $apiKey = env('GEMINI_API_KEY');
        $url = "https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent?key={$apiKey}";

        foreach ($data as $index => $row) {
            $textToEmbed = "Provinsi: {$row->provinsi}. Kabupaten/Kota: {$row->nama_kab_kota}. RDTR: {$row->rdtr}";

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
                    $this->error("Gagal no {$row->id}: " . $response->body());
                    continue;
                }

                $vectorValues = $response->json()['embedding']['values'];
                $vectorString = '[' . implode(',', $vectorValues) . ']';

                DB::table('rdtr')
                    ->where('id', $row->id) 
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