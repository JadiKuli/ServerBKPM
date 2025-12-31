<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MainController extends Controller
{
    public function consult(Request $request)
    {
        $request->validate(['question' => 'required|string']);
        $userQuestion = $request->input('question');

        try {
            $vector = $this->getVectorEmbedding($userQuestion);
            $similarDocs = $this->findSimilarDocuments($vector);

            if ($similarDocs->isEmpty() || $similarDocs->first()->distance > 0.6) {
                return response()->json([
                    'status' => 'no_relevant_data',
                    'message' => 'Tidak ditemukan data KBLI yang relevan untuk pertanyaan Anda.'
                ]);
            }

            $answer = $this->askGroqAI($userQuestion, $similarDocs);
            return response()->json([
                'status' => 'success',
                'data' => $answer
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Terjadi kesalahan sistem',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    private function getVectorEmbedding($text)
    {
        $apiKey = env('GEMINI_API_KEY');
        $url = "https://generativelanguage.googleapis.com/v1beta/models/text-embedding-004:embedContent?key={$apiKey}";

        $response = Http::post($url, [
            'model' => 'models/text-embedding-004',
            'content' => ['parts' => [['text' => $text]]]
        ]);

        if ($response->failed()) {
            throw new \Exception('Gagal memproses embedding ke Gemini.');
        }

        return $response->json()['embedding']['values'];
    }

    private function findSimilarDocuments($vectorValues)
    {
        $vectorString = '[' . implode(',', $vectorValues) . ']';

        return DB::table('kbli_data')
            ->select('kode_kbli', 'judul_kbli', 'document')
            ->selectRaw("vectorize <=> ? as distance", [$vectorString])
            ->orderBy('distance', 'asc')
            ->limit(5)
            ->get();
    }

    private function askGroqAI($question, $contextDocs)
    {
        $contextText = "";
        foreach ($contextDocs as $doc) {
            $contextText .= "Kode: {$doc->kode_kbli}\nJudul: {$doc->judul_kbli}\nIsi: {$doc->document}\n---\n";
        }

        $prompt = <<<EOT
            Anda adalah asisten KBLI. Jawab pertanyaan user berdasarkan data berikut.
            Format jawaban WAJIB JSON: {"kode_kbli": "", "judul_kbli": "", "is_done": false, "skala": "", "document": "", "penjelasan": ""}
            
            Aturan:
            - is_done bernilai true jika pengguna menyertakan nominal modal.
            - Skala: "kecil" (<50jt), "menengah" (50jt-1M), "besar" (>1M).
            - Field tidak boleh null.
            
            DATA DARI DATABASE:
            {$contextText}

            PERTANYAAN USER:
            {$question}
        EOT;

        $apiKey = env('GROQ_API_KEY');

        $response = Http::withToken($apiKey)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => 'openai/gpt-oss-120b',
                'messages' => [
                    ['role' => 'system', 'content' => $prompt],
                    ['role' => 'user', 'content' => $question]
                ],
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object']
            ]);

        if ($response->failed()) {
            throw new \Exception('Gagal menghubungi Groq API: ' . $response->body());
        }

        $content = $response->json()['choices'][0]['message']['content'];
        return json_decode($content, true);
    }

    public function getDataKbli(Request $request)
    {
        $data = DB::table('kbli_data')->select('kode_kbli', 'judul_kbli', 'document')->paginate(
            perPage: 10
        );
        return response()->json($data);
    }
}
