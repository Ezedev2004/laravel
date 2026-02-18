<?php

namespace App\Http\Controllers;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ArticleController extends Controller
{
    /**
     * Liste publique avec pagination et filtres
     */
    public function index(Request $request)
    {
        $query = Article::query()->where('is_active', true);

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('min_price')) {
            $query->where('price', '>=', $request->min_price);
        }

        if ($request->filled('max_price')) {
            $query->where('price', '<=', $request->max_price);
        }

        $articles = $query->latest()->paginate(20);

        return response()->json($articles);
    }

    public function show(Article $article)
    {
        abort_if(!$article->is_active, 404);
        return response()->json($article);
    }

    /**
     * ADMIN: Créer un article
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'required|string',
            'price'       => 'required|numeric|min:0',
            'stock'       => 'required|integer|min:0',
            'category'    => 'required|string|max:100',
            'image'       => 'nullable|image|max:5120',
            'is_active'   => 'boolean',
        ]);

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('articles', 'public');
        }

        $article = Article::create($validated);

        return response()->json(['message' => 'Article créé', 'article' => $article], 201);
    }

    /**
     * ADMIN: Modifier un article
     */
    public function update(Request $request, Article $article)
    {
        $validated = $request->validate([
            'name'        => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'price'       => 'sometimes|numeric|min:0',
            'stock'       => 'sometimes|integer|min:0',
            'category'    => 'sometimes|string|max:100',
            'image'       => 'nullable|image|max:5120',
            'is_active'   => 'sometimes|boolean',
        ]);

        if ($request->hasFile('image')) {
            if ($article->image) {
                Storage::disk('public')->delete($article->image);
            }
            $validated['image'] = $request->file('image')->store('articles', 'public');
        }

        $article->update($validated);

        return response()->json(['message' => 'Article mis à jour', 'article' => $article]);
    }

    /**
     * ADMIN: Supprimer un article
     */
    public function destroy(Article $article)
    {
        if ($article->image) {
            Storage::disk('public')->delete($article->image);
        }
        $article->delete();

        return response()->json(['message' => 'Article supprimé']);
    }
}