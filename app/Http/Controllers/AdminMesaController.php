<?php

namespace App\Http\Controllers;

use App\Models\Mesa;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminMesaController extends Controller
{
    public function index()
    {
        $mesas = Mesa::with('mozo')->orderBy('numero')->get();
        return view('admin.mesas.index', compact('mesas'));
    }

    private function formulario(?Mesa $mesa = null): array
    {
        $estados = Mesa::ESTADOS;
        // Conservar estados anteriores hasta que el administrador decida cambiarlos.
        if ($mesa && !array_key_exists($mesa->estado, $estados)) {
            $estados[$mesa->estado] = $mesa->estado_texto . ' (estado anterior)';
        }
        $mozos = User::where('role', 'mozo')->where('estado', 'activo')->orderBy('name')->get();
        return compact('mesa', 'estados', 'mozos');
    }

    public function create()
    {
        return view('admin.mesas.create', $this->formulario());
    }

    private function datos(Request $request, ?Mesa $mesa = null): array
    {
        $estados = array_keys(Mesa::ESTADOS);
        if ($mesa) {
            $estados[] = $mesa->estado;
        }
        $datos = $request->validate([
            'numero' => ['required', 'integer', 'min:1', 'max:2147483647', Rule::unique('mesas', 'numero')->ignore($mesa)],
            'estado' => ['required', Rule::in($estados)],
            'mozo_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(function ($query) use ($mesa) {
                $query->where('role', 'mozo')->where(function ($query) use ($mesa) {
                    $query->where('estado', 'activo');
                    if ($mesa && $mesa->mozo_id) {
                        $query->orWhere('id', $mesa->mozo_id);
                    }
                });
            })],
            'cantidad_personas' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ], [
            'numero.unique' => 'Ya existe una mesa con ese número.',
            'mozo_id.exists' => 'Seleccioná un mozo activo válido.',
            'estado.in' => 'Seleccioná un estado válido.',
            'cantidad_personas.min' => 'La cantidad de personas no puede ser negativa.',
        ]);
        $datos['mozo_id'] = $datos['mozo_id'] ?? null;

        // Si el administrador deja una mesa libre con mozo y al menos 1 persona,
// hay gente sentada: pasa sola a «En espera de pedido».
if (
    $datos['estado'] === 'libre' &&
    $datos['mozo_id'] !== null &&
    (int) $datos['cantidad_personas'] >= 1
) {
    $datos['estado'] = 'ocupada';
}
        // Una mesa con clientes esperando necesita un mozo asignado que los atienda.
        // Se mira el resultado final: el estado y el mozo se pueden cambiar a la vez.
        if (
            in_array($datos['estado'], Mesa::ESTADOS_CON_MOZO, true) &&
            $datos['mozo_id'] === null
        ) {
            throw ValidationException::withMessages([
                'mozo_id' =>
                    'Asigná un mozo a la mesa antes de pasarla a «' . Mesa::ESTADOS[$datos['estado']] . '».',
            ]);
        }
                // También hace falta saber cuántas personas hay: una mesa en espera sin personas no tiene sentido.
        if (
            in_array($datos['estado'], Mesa::ESTADOS_CON_MOZO, true) &&
            (int) $datos['cantidad_personas'] < 1
        ) {
            throw ValidationException::withMessages([
                'cantidad_personas' =>
                    'Indicá cuántas personas hay en la mesa (al menos 1) antes de pasarla a «' . Mesa::ESTADOS[$datos['estado']] . '».',
            ]);
        }
        return $datos;
    }

    public function store(Request $request)
    {
    $datos = $this->datos($request);

    $datos['inicio_espera'] = $datos['estado'] === 'ocupada'
        ? now()
        : null;

    $mesa = Mesa::create($datos);return redirect()
        ->route('admin.mesas.show', $mesa)
        ->with('success', 'Mesa creada correctamente.');
    }

    public function show(Mesa $mesa)
    {
        $mesa->load('mozo');
        return view('admin.mesas.show', compact('mesa'));
    }

    public function edit(Mesa $mesa)
    {
        $mesa->load('mozo');
        return view('admin.mesas.edit', $this->formulario($mesa));
    }

    public function update(Request $request, Mesa $mesa)
    {
        return DB::transaction(function () use ($request, $mesa) {
            $mesa = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
            $datos = $this->datos($request, $mesa);

            if ($mesa->comandaAbierta()->exists()) {
                $cambiaEstado = $datos['estado'] !== $mesa->estado;
                $cambiaMozo = (int) $datos['mozo_id'] !== (int) $mesa->mozo_id;

                if ($cambiaEstado || $cambiaMozo) {
                    return back()->withErrors([
                        'estado' => 'La mesa tiene una comanda abierta. Cerrala desde el tablero de mesas antes de cambiar su estado o encargado.',
                    ])->withInput();
                }

                $datos['inicio_espera'] = $mesa->inicio_espera;
            } else {
                if ($mesa->estado !== 'libre' && $datos['estado'] === 'libre') {
                    if (! $request->boolean('confirmar_cierre')) {
                        throw ValidationException::withMessages([
                            'estado' => 'Confirmá el cierre de la mesa para guardar el cambio.',
                        ]);
                    }

                    $datos['mozo_id'] = null;
                    $datos['cantidad_personas'] = 0;
                }

                $datos['inicio_espera'] = match ($datos['estado']) {
                    'ocupada' => $mesa->inicio_espera ?? now(),
                    'pendiente_de_cierre' => $mesa->inicio_espera,
                    default => null,
                };
            }

            $mesa->update($datos);

            return redirect()
                ->route('admin.mesas.show', $mesa)
                ->with('success', 'Mesa actualizada correctamente.');
        });
    }

    public function cambiarActividad(Mesa $mesa)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($mesa) {
            $mesa = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();

            if ($mesa->activa && $mesa->comandaAbierta()->exists()) {
                return redirect()->route('admin.mesas.index')
                    ->with('error', 'Primero debés cerrar la comanda antes de desactivar la mesa.');
            }

            $activar = ! $mesa->activa;
            $mesa->update([
                'activa' => $activar,
                'estado' => 'libre',
                'mozo_id' => null,
                'cantidad_personas' => 0,
                'inicio_espera' => null,
            ]);

            return redirect()->route('admin.mesas.index')->with(
                'success',
                $activar ? 'Mesa reactivada correctamente.' : 'Mesa desactivada correctamente.'
            );
        });
    }

    public function destroy(Mesa $mesa)
{
    $tieneComandas = \App\Models\Comanda::where('mesa_id', $mesa->id)
        ->exists();

    if ($tieneComandas) {
        return redirect()
            ->route('admin.mesas.index')
            ->with(
                'error',
                'No se puede eliminar esta mesa porque tiene comandas asociadas. Debe conservarse para mantener el historial.'
            );
    }

    $mesa->delete();

    return redirect()
        ->route('admin.mesas.index')
        ->with('success', 'Mesa eliminada correctamente.');
}
}
