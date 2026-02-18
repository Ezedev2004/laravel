<?php

namespace App\Http\Controllers;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SearchController extends Controller
{
    /**
     * Recherche textuelle (barre de recherche)
     */
    public function searchByText(Request $request)
    {
        $request->validate(['query' => 'required|string|min:1|max:255']);

        $q = $request->input('query');

        $articles = Article::where('is_active', true)
            ->where(function ($query) use ($q) {
                $query->where('name', 'LIKE', "%{$q}%")
                      ->orWhere('description', 'LIKE', "%{$q}%")
                      ->orWhere('category', 'LIKE', "%{$q}%");
            })
            ->paginate(20);

        return response()->json($articles);
    }

    /**
     * Recherche vocale : le client envoie un fichier audio ou le texte transcrit
     * On peut utiliser Google Speech-to-Text ou traiter le texte directement
     */
    public function searchByVoice(Request $request)
    {
        $request->validate([
            'audio'       => 'nullable|file|mimes:webm,mp3,wav,ogg,m4a|max:10240',
            'transcribed' => 'nullable|string|max:255',
        ]);

        // Si le texte est déjà transcrit côté Flutter (speech_to_text package)
        if ($request->filled('transcribed')) {
            return $this->searchByText(new Request(['query' => $request->transcribed]));
        }

        // Sinon transcrire via Google Speech-to-Text
        if ($request->hasFile('audio')) {
            $audioContent = base64_encode(file_get_contents($request->file('audio')->path()));

            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])->post('https://speech.googleapis.com/v1/speech:recognize?key=' . config('services.google.speech_key'), [
                'config' => [
                    'encoding'        => 'WEBM_OPUS',
                    'sampleRateHertz' => 48000,
                    'languageCode'    => 'fr-FR',
                    'alternativeLanguageCodes' => ['en-US'],
                ],
                'audio' => ['content' => $audioContent],
            ]);

            $transcribed = $response->json('results.0.alternatives.0.transcript', '');

            if ($transcribed) {
                return $this->searchByText(new Request(['query' => $transcribed]));
            }

            return response()->json(['message' => 'Transcription impossible', 'results' => []], 200);
        }

        return response()->json(['message' => 'Aucun audio fourni'], 422);
    }

    /**
     * Recherche par image : utilise Google Vision API pour identifier l'objet
     */
    public function searchByImage(Request $request)
    {
        $request->validate([
            'image' => 'required|image|max:10240',
        ]);

        $imageContent = base64_encode(file_get_contents($request->file('image')->path()));

        $response = Http::post('https://vision.googleapis.com/v1/images:annotate?key=' . config('services.google.vision_key'), [
            'requests' => [[
                'image'    => ['content' => $imageContent],
                'features' => [
                    ['type' => 'LABEL_DETECTION',   'maxResults' => 10],
                    ['type' => 'OBJECT_LOCALIZATION','maxResults' => 5],
                    ['type' => 'WEB_DETECTION',      'maxResults' => 5],
                ],
            ]],
        ]);

        $data = $response->json('responses.0');

        // Extraire les labels pertinents
        $labels = collect($data['labelAnnotations'] ?? [])
            ->pluck('description')
            ->take(5)
            ->toArray();

        $objects = collect($data['localizedObjectAnnotations'] ?? [])
            ->pluck('name')
            ->take(3)
            ->toArray();

        $webLabels = collect($data['webDetection']['webEntities'] ?? [])
            ->pluck('description')
            ->filter()
            ->take(3)
            ->toArray();

        $keywords = array_unique(array_merge($objects, $labels, $webLabels));

        if (empty($keywords)) {
            return response()->json(['message' => 'Aucun objet reconnu', 'results' => []], 200);
        }

        // Rechercher avec les mots-clés extraits
        $query = Article::where('is_active', true);
        foreach ($keywords as $keyword) {
            $query->orWhere('name', 'LIKE', "%{$keyword}%")
                  ->orWhere('description', 'LIKE', "%{$keyword}%")
                  ->orWhere('category', 'LIKE', "%{$keyword}%");
        }

        $articles = $query->paginate(20);

        return response()->json([
            'detected_keywords' => $keywords,
            'results'           => $articles,
        ]);
    }
}