<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Order;
use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * ADMIN: Liste paginée de tous les utilisateurs
     */
    public function index(Request $request)
    {
        $query = User::query();

        // Filtres
        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $q = $request->search;
            $query->where(function ($q2) use ($q) {
                $q2->where('name',  'LIKE', "%{$q}%")
                   ->orWhere('email', 'LIKE', "%{$q}%")
                   ->orWhere('phone', 'LIKE', "%{$q}%");
            });
        }

        $users = $query->latest()->paginate(20);

        return response()->json($users);
    }

    /**
     * ADMIN: Détail d'un utilisateur avec ses commandes
     */
    public function show(User $user)
    {
        $user->loadCount('orders');
        $user->load(['orders' => function ($q) {
            $q->latest()->limit(5)->with('article');
        }]);

        return response()->json($user);
    }

    /**
     * ADMIN: Créer un utilisateur
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'phone'    => 'required|string|max:20|unique:users,phone',
            'password' => 'required|string|min:8',
            'role'     => 'required|in:admin,customer',
            'status'   => 'sometimes|in:active,inactive',
        ]);

        $validated['password'] = Hash::make($validated['password']);

        $user = User::create($validated);

        return response()->json([
            'message' => 'Utilisateur créé avec succès',
            'user'    => $user,
        ], 201);
    }

    /**
     * ADMIN: Modifier un utilisateur
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name'     => 'sometimes|string|max:255',
            'email'    => ['sometimes', 'email', Rule::unique('users')->ignore($user->id)],
            'phone'    => ['sometimes', 'string', 'max:20', Rule::unique('users')->ignore($user->id)],
            'password' => 'sometimes|string|min:8',
            'role'     => 'sometimes|in:admin,customer',
            'status'   => 'sometimes|in:active,inactive',
        ]);

        if (isset($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        }

        $user->update($validated);

        return response()->json([
            'message' => 'Utilisateur mis à jour',
            'user'    => $user->fresh(),
        ]);
    }

    /**
     * ADMIN: Supprimer un utilisateur
     * Interdit de supprimer un admin ou soi-même
     */
    public function destroy(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas supprimer votre propre compte.',
            ], 403);
        }

        if ($user->role === 'admin') {
            return response()->json([
                'message' => 'Impossible de supprimer un compte administrateur.',
            ], 403);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'Utilisateur supprimé avec succès']);
    }

    /**
     * ADMIN: Activer / Désactiver un compte
     */
    public function toggleStatus(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas désactiver votre propre compte.',
            ], 403);
        }

        $newStatus = $user->status === 'active' ? 'inactive' : 'active';
        $user->update(['status' => $newStatus]);

        // Révoquer les tokens si désactivé
        if ($newStatus === 'inactive') {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => $newStatus === 'active'
                ? "Compte de {$user->name} activé"
                : "Compte de {$user->name} désactivé",
            'status'  => $newStatus,
        ]);
    }

    /**
     * ADMIN: Statistiques générales du tableau de bord
     */
    public function stats()
    {
        $totalRevenue = Order::where('status', 'completed')->sum('total_amount');

        $stats = [
            'users_count'    => User::count(),
            'customers_count'=> User::where('role', 'customer')->count(),
            'admins_count'   => User::where('role', 'admin')->count(),
            'active_users'   => User::where('status', 'active')->count(),
            'articles_count' => Article::count(),
            'active_articles'=> Article::where('is_active', true)->count(),
            'orders_count'   => Order::count(),
            'completed_orders'=> Order::where('status', 'completed')->count(),
            'pending_orders' => Order::where('status', 'pending')->count(),
            'failed_orders'  => Order::where('status', 'failed')->count(),
            'revenue'        => number_format($totalRevenue, 0, ',', ' '),
            'revenue_raw'    => $totalRevenue,

            // Répartition paiements
            'payment_breakdown' => Order::where('status', 'completed')
                ->selectRaw('payment_method, COUNT(*) as count, SUM(total_amount) as total')
                ->groupBy('payment_method')
                ->get(),

            // 7 dernières commandes
            'recent_orders' => Order::with(['user:id,name,email', 'article:id,name'])
                ->latest()
                ->limit(7)
                ->get(),
        ];

        return response()->json($stats);
    }
}