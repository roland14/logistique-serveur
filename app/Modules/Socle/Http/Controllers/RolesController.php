<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Modules\Socle\Http\Requests\RoleModificationRequest;
use App\Modules\Socle\Http\Requests\RoleRequest;
use App\Modules\Socle\Http\Resources\RoleResource;
use App\Modules\Socle\Models\PermissionCatalogue;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Administration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /v1/admin/roles et /v1/admin/permissions */
class RolesController
{
    public function __construct(private readonly Administration $admin) {}

    /** Catalogue des permissions, par module (pour les cases à cocher de l'écran des rôles). */
    public function permissions(): JsonResponse
    {
        return response()->json(PermissionCatalogue::orderBy('module')->orderBy('code')->get()
            ->map(fn ($p) => ['code' => $p->code, 'module' => $p->module, 'libelle' => $p->libelle, 'par_site' => $p->par_site])
            ->values());
    }

    /** Lisible par qui gère les rôles ou attribue les droits. */
    public function index(Request $request): JsonResponse
    {
        $droits = Connecte::depuis($request)->droits();
        if (! $droits->a('admin.affectations.gerer')) {
            $droits->exiger('admin.roles.gerer');
        }

        return response()->json(RoleResource::collection(Role::avecDetails()->orderBy('nom')->get())->resolve());
    }

    public function store(RoleRequest $request): JsonResponse
    {
        $r = $this->admin->creerRole(Connecte::depuis($request), $request->validated());

        return response()->json((new RoleResource(Role::avecDetails()->findOrFail($r->id)))->resolve(), 201);
    }

    public function update(RoleModificationRequest $request, Role $role): JsonResponse
    {
        $this->admin->modifierRole(Connecte::depuis($request), $role, $request->validated());

        return response()->json((new RoleResource(Role::avecDetails()->findOrFail($role->id)))->resolve());
    }

    public function destroy(Request $request, Role $role): Response
    {
        $this->admin->supprimerRole(Connecte::depuis($request), $role);

        return response()->noContent();
    }
}
