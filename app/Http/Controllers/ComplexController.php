<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

class ComplexController extends Controller
{
    public function consult(Request $request)
    {
        $request->validate(['question' => 'required|string']);
        $userQuestion = $request->input('question');

        try {
            $formalQuery = $this->refineQueryToFormal($userQuestion);
            $vector = $this->getVectorEmbedding($formalQuery);
            $similarDocs = $this->searchVectorDb($vector);

            if ($similarDocs->isEmpty() || $similarDocs->first()->distance > 0.6) {
                return response()->json([
                    'status' => 'not_found',
                    'message' => 'Tidak ditemukan data KBLI yang relevan.',
                    'debug_formal_query' => $formalQuery
                ]);
            }

            $finalAnswer = $this->generateFinalAnswer($userQuestion, $similarDocs);
            if ($finalAnswer['is_done'] === true) {
                $response_final = Http::post('http://llm_backend:5000/kbli/lookup', [
                    'kbli_code' => $finalAnswer['kode_kbli'],
                    'document_name' => $finalAnswer['document'],
                    'skala_usaha' => $finalAnswer['skala']
                ]);

                $location = $finalAnswer['lokasi'];
                $vector_location = $this->getVectorEmbedding($location);
                $similarLocation = $this->searchVectorLocationDb($vector_location);

                if ($similarLocation->isEmpty() || $similarLocation->first()->distance > 0.4) {
                    $rdtr = 30;
                } else {
                    $rdtr = 1;
                }

                $prompt_final = <<<EOT
                    Ada data raw seperti ini {$response_final->body()},
                    Tolong kembalikan ke user dalam bentuk kalimat yang mudah di mengerti berdasarkan data tersebut.
                    Berikan informasi apabila Tingkat resiko rendah dan menengah rendah membutuhkan SPPL, menengah tinggi membutuhkan UKL UPL, dan tinggi membutuhkan AMDAL.
                    Untuk waktu pembuatan izin lingkungan, SPPL 1 hari, UKL UPL 6 hari, AMDAL 53 hari.
                    Untuk waktu pembuatan izin usaha, berdasarkan jangka waktu penerbitan, apabila jangka waktu penerbitan otomatis maka 1 hari, apabila tidak otomatis sesuai dengan hari yang ditentukan. Tidak perlu me-mention otomatisnya, berikan harinya saja.
                    Untuk waktu penerbitan RDTR adalah {$rdtr} hari.

                    Susun kata katanya agar terkesan ramah dan membantu.
                    Berikan dalam bentuk paragraf yang rapi dan mudah dipahami. Tanpa enter, tanpa karakter aneh apapun.
                    Jangan ada format teks seperti markdown, HTML, atau lainnya.
                    Gunakan bahasa Indonesia yang baik dan benar.
                    Standar format Jawaban:
                        "Halo!"
                        Jawaban Kamu disini.
                        "Informasi ini hanya bersifat sebagai panduan umum, untuk informasi lebih lanjut silahkan hubungi dinas terkait."
                    EOT;

                $apiKey = config('services.groq.api_key');
                $response = Http::withToken($apiKey)->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => 'openai/gpt-oss-120b',
                    'messages' => [
                        ['role' => 'system', 'content' => $prompt_final],
                        ['role' => 'user', 'content' => $response_final->body()]
                    ],
                    'temperature' => 0.1
                ]);

                if ($response->failed()) {
                    throw new \Exception('Gagal mendapatkan jawaban final dari Groq: ' . $response->body());
                }

                return response()->json([
                    'status' => 'complete',
                    'data' => $response->json()['choices'][0]['message']['content']
                ]);
            } else {
                if (!$finalAnswer['skala']) {
                    return response()->json([
                        'status' => 'incomplete',
                        'data' => 'Halo! Kode KBLI untuk usaha ini adalah ' . $finalAnswer['kode_kbli'] . ' dengan judul ' . $finalAnswer['judul_kbli'] . '. Silahkan lengkapi informasi modal usaha untuk informasi lebih lanjut.'
                    ]);
                } else if (!$finalAnswer['lokasi']) {
                    return response()->json([
                        'status' => 'incomplete',
                        'data' => 'Halo! Kode KBLI untuk usaha ini adalah ' . $finalAnswer['kode_kbli'] . ' dengan judul ' . $finalAnswer['judul_kbli'] . '. Silahkan lengkapi informasi lokasi untuk informasi lebih lanjut.'
                    ]);
                } else {
                    return response()->json([
                        'status' => 'incomplete',
                        'data' => 'Halo! Kode KBLI untuk usaha ini adalah ' . $finalAnswer['kode_kbli'] . ' dengan judul ' . $finalAnswer['judul_kbli'] . '. Silahkan lengkapi informasi modal usaha dan lokasi untuk informasi lebih lanjut.'
                    ]);
                }
            }
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'line' => $e->getLine()
            ], 500);
        }
    }

    private function refineQueryToFormal($userQuestion)
    {
        $apiKey = config('services.groq.api_key');
        $prompt = <<<EOT
            Kamu adalah ahli terminologi bisnis Indonesia.
            Tugas: Terjemahkan pertanyaan pengguna menjadi Keyword Formal standar KBLI (Klasifikasi Baku Lapangan Usaha Indonesia).
            Hanya berikan output keywordnya saja, tanpa basa-basi.

            Contoh:
            "Jualan hape" -> "Perdagangan eceran alat telekomunikasi dan ponsel"
            "Buka warkop" -> "Penyediaan minuman, kedai kopi, kafe"

            Input: "{$userQuestion}"
            Output Formal:
            EOT;

        $response = Http::withToken($apiKey)->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => 'openai/gpt-oss-120b',
            'messages' => [
                ['role' => 'system', 'content' => $prompt],
                ['role' => 'user', 'content' => $userQuestion]
            ],
            'temperature' => 0.1
        ]);

        if ($response->failed()) throw new \Exception("Gagal menghubungi Groq (Refine Query): " . $response->body());

        return $response->json()['choices'][0]['message']['content'] ?? $userQuestion;
    }

    private function getVectorEmbedding($text)
    {
        $apiKey = config('services.gemini.api_key');
        $url = "https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent?key={$apiKey}";

        $response = Http::post($url, [
            'model' => 'models/text-embedding-004',
            'content' => ['parts' => [['text' => $text]]]
        ]);

        if ($response->failed()) throw new \Exception("Gagal embedding ke Gemini: " . $response->body());
        $values = $response->json()['embedding']['values'] ?? null;

        if (!$values) throw new \Exception("Gemini tidak mengembalikan nilai vector.");
        return '[' . implode(',', $values) . ']';
    }

    private function searchVectorDb($vectorString)
    {
        return DB::table('kbli_data')
            ->select('kode_kbli', 'judul_kbli', 'document')
            ->selectRaw("vectorize <=> '{$vectorString}' as distance")
            ->orderBy('distance', 'asc')
            ->limit(5)
            ->get();
    }

    private function searchVectorLocationDb($vectorString)
    {
        return DB::table('rdtr')
            ->select('provinsi', 'nama_kab_kota', 'rdtr')
            ->selectRaw("vectorize <=> '{$vectorString}' as distance")
            ->orderBy('distance', 'asc')
            ->limit(1)
            ->get();
    }

    private function generateFinalAnswer($originalUserQuestion, $docs)
    {
        $contextText = "";
        foreach ($docs as $doc) {
            $contextText .= "Kode: {$doc->kode_kbli} | Judul: {$doc->judul_kbli} | Doc: {$doc->document}\n";
        }

        $systemPrompt = <<<EOT
            Anda adalah asisten perizinan bisnis (OSS).
            Tugas: Analisis pertanyaan user dan cocokkan dengan DATA RELEVAN di bawah.

            Aturan Output (WAJIB JSON):
            {"kode_kbli": "string", "judul_kbli": "string", "is_done": boolean, "skala": "string", "document": "string", "lokasi": "string"}

            Logic:
            1. is_done: bernilai true JIKA user menyebutkan nominal modal usaha dan lokasi. Jika tidak, false.
            2. skala:
            - < 5 Milyar -> "kecil"
            - 5 Milyar - 10 Milyar -> "menengah"
            - > 10 Milyar -> "besar"
            - Tidak sebut modal -> "" (string kosong)
            3. document: ambil dari data relevan (misal: document_1).
            4. lokasi: ambil dari input user. Jika tidak ada, kosongkan.

            DATA RELEVAN:
            {$contextText}
            EOT;

        $apiKey = config('services.groq.api_key');
        $response = Http::withToken($apiKey)->post('https://api.groq.com/openai/v1/chat/completions', [
            'model' => 'openai/gpt-oss-120b',
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $originalUserQuestion]
            ],
            'temperature' => 0.1,
            'response_format' => ['type' => 'json_object']
        ]);

        if ($response->failed()) throw new \Exception("Gagal generate final answer: " . $response->body());

        $content = $response->json()['choices'][0]['message']['content'];
        return json_decode($content, true);
    }
}
