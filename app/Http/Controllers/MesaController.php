<?php

namespace App\Http\Controllers;

use App\Models\Mesa;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MesaController extends Controller
{
    public function index(Request $request)
{
    $usuario = $request->user();

    // El filtro solo se aplica a los mozos.
    $soloMisMesas = $usuario->role === 'mozo'
        && $request->query('vista') === 'mis-mesas';

    $consulta = Mesa::with([
        'mozo',
        'comandaAbierta.detalles.producto',
    ])->where('activa', true);

    if ($soloMisMesas) {
        $consulta->where('mozo_id', $usuario->id);
    }

    $mesas = $consulta
        ->orderBy('numero')
        ->get();

    $productos = Producto::activos()
        ->orderBy('categoria')
        ->orderBy('nombre')
        ->get()
        ->groupBy('categoria');

    $comandaParaAbrir = $request->integer('comanda') ?: null;

    return view('mesas.index', compact(
        'mesas',
        'productos',
        'comandaParaAbrir',
        'soloMisMesas'
    ));
}
    public function tiempos(Request $request)
    {
        $consulta = Mesa::where('activa', true);
        if ($request->user()->role === 'mozo' && $request->query('vista') === 'mis-mesas') {
            $consulta->where('mozo_id', $request->user()->id);
        }

        return response()->json([
            'servidor' => now()->getTimestampMs(),
            'mesas' => $consulta->get()->map(fn (Mesa $mesa) => [
                'id' => $mesa->id,
                'numero' => $mesa->numero,
                // El aviso se calcula en el servidor y solo corresponde al mozo asignado.
                'alerta' => $request->user()->role === 'mozo'
                    && (int) $mesa->mozo_id === (int) $request->user()->id
                    && $mesa->estado_visual === 'pendiente_de_cierre',
                'episodio' => $mesa->inicio_espera?->toIso8601String() ?? 'manual',
                'desde' => $mesa->estado !== 'libre' && $mesa->ultimo_pedido_en
                    ? $mesa->ultimo_pedido_en->getTimestampMs()
                    : null,
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, Mesa $mesa)
    {
        $this->verificarAcceso($request, $mesa);

        $mesa->load('mozo');

        return view('mesas.show', compact('mesa'));
    }

    public function cambiarEstado(Request $request, Mesa $mesa)
{
    $this->verificarAcceso($request, $mesa);

    $datos = $request->validate([
        'estado' => [
            'required',
            Rule::in(array_keys(Mesa::ESTADOS)),
        ],
    ]);

    DB::transaction(function () use ($request, $mesa, $datos) {
        $mesaActual = Mesa::whereKey($mesa->id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless($mesaActual->activa, 409, 'Esta mesa está desactivada. Actualizá la pantalla.');
                // Una mesa con clientes esperando necesita un mozo asignado que los atienda.
        if (
            in_array($datos['estado'], Mesa::ESTADOS_CON_MOZO, true) &&
            $mesaActual->mozo_id === null
        ) {
            throw ValidationException::withMessages([
                'estado' =>
                    'Asigná un mozo a la mesa antes de pasarla a «' . Mesa::ESTADOS[$datos['estado']] . '».',
            ]);
        }
            // El mozo debe cerrar la comanda antes de liberar la mesa.
                    // Una mesa con clientes esperando también necesita saber cuántas personas hay.
        if (
            in_array($datos['estado'], Mesa::ESTADOS_CON_MOZO, true) &&
            (int) $mesaActual->cantidad_personas < 1
        ) {
            throw ValidationException::withMessages([
                'estado' =>
                    'Indicá cuántas personas hay en la mesa antes de pasarla a «' . Mesa::ESTADOS[$datos['estado']] . '»: usá «Registrar atención» (mozo) o «Editar» (administrador).',
            ]);
        }
        if ($datos['estado'] === 'libre') {
            $esAdmin = $request->user()->role === 'admin';
            $comanda = $mesaActual->comandaAbierta()->first();

            if ($comanda) {
                if ($esAdmin && $request->expectsJson()) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json([
                            'codigo' => 'cerrar_comanda',
                            'message' => 'Primero debés cerrar la comanda. Al cerrarla, la mesa quedará libre.',
                            'comanda_id' => $comanda->id,
                            'url_cerrar' => route('comandas.cerrar', $comanda),
                        ], 409)
                    );
                }

                throw ValidationException::withMessages([
                    'estado' => 'Primero debés cerrar la comanda antes de pasar la mesa a libre.',
                ]);
            }

            if ($esAdmin && $mesaActual->estado !== 'libre' && ! $request->boolean('confirmar_cierre')) {
                $mensaje = "¿Querés cerrar la mesa {$mesaActual->numero}? La mesa quedará libre y se quitará el mozo asignado.";

                if ($request->expectsJson()) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(
                        response()->json(['codigo' => 'confirmar_cierre', 'message' => $mensaje], 409)
                    );
                }

                throw ValidationException::withMessages([
                    'estado' => 'Confirmá el cierre desde el botón «Cerrar mesa».',
                ]);
            }
        }

        // "reservada" representa Mesa atendida en este proyecto.
        if (in_array($datos['estado'], ['reservada', 'atendida'], true)) {
            $comanda = $mesaActual->comandaAbierta()->first();

            $tieneProductos = $comanda &&
                $comanda->detalles()
                    ->where('cantidad', '>', 0)
                    ->exists();

            if (!$tieneProductos) {
                throw ValidationException::withMessages([
                    'estado' =>
                        'Para marcar la mesa como atendida, cargá al menos un producto en la comanda.',
                ]);
            }

            $datos['inicio_espera'] = null;
        }

        // Sin comanda abierta, liberar la mesa también termina la atención.
        if ($datos['estado'] === 'libre' && $request->user()->role === 'admin') {
            $datos['mozo_id'] = null;
            $datos['cantidad_personas'] = 0;
            $datos['inicio_espera'] = null;
            $datos['ultimo_pedido_en'] = null;
        }

        $mesaActual->update($datos);
    });

    if ($request->expectsJson()) {
        // Reutilizar la vista mantiene el estado, los permisos y los botones consistentes.
        return response()->json([
            'mensaje' => 'Estado actualizado correctamente.',
            'html' => $this->index($request)->render(),
        ])->header('Cache-Control', 'no-store');
    }

    return redirect()
        ->route('mesas')
        ->with('success', 'Estado actualizado correctamente.');
}

    /**
 * Tomar una mesa libre y registrar al mozo y las personas.
 */
public function atender(Request $request, Mesa $mesa)
{
    $usuario = $request->user();

    abort_unless(
        $usuario &&
        $usuario->role === 'mozo' &&
        $usuario->estado === 'activo',
        403,
        'No tenés permiso para atender esta mesa.'
    );

    $datos = $request->validate([
        'cantidad_personas' => ['required', 'integer', 'min:1'],
    ], [
        'cantidad_personas.required' =>
            'Ingresá la cantidad de personas para registrar la atención.',
        'cantidad_personas.integer' =>
            'La cantidad de personas debe ser un número entero.',
        'cantidad_personas.min' =>
            'La cantidad de personas debe ser al menos 1.',
    ]);

    DB::transaction(function () use ($mesa, $usuario, $datos) {
        $mesaActual = Mesa::whereKey($mesa->id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless($mesaActual->activa, 409, 'Esta mesa está desactivada. Actualizá la pantalla.');

        if ($mesaActual->estado !== 'libre') {
            throw ValidationException::withMessages([
                'mesa' =>
                    'La mesa ya no está libre. Actualizá la pantalla.',
            ]);
        }

        if (
            $mesaActual->mozo_id !== null &&
            (int) $mesaActual->mozo_id !== (int) $usuario->id
        ) {
            throw ValidationException::withMessages([
                'mesa' =>
                    'El administrador asignó esta mesa a otro mozo.',
            ]);
        }

        if ($mesaActual->comandaAbierta()->exists()) {
            throw ValidationException::withMessages([
                'mesa' =>
                    'Esta mesa tiene una comanda abierta y no se puede tomar.',
            ]);
        }

        $mesaActual->update([
            'mozo_id' => $usuario->id,
            'cantidad_personas' => (int) $datos['cantidad_personas'],
            'estado' => 'ocupada',
            'inicio_espera' => now(),
            'ultimo_pedido_en' => now(),
        ]);
    });

    return redirect()
        ->route('mesas')
        ->with(
            'success',
            'Atención registrada en la mesa '.$mesa->numero.'.'
        );
}
    /**
     * Permitir acceso al administrador o al mozo asignado.
     */
    private function verificarAcceso(Request $request, Mesa $mesa): void
    {
        abort_unless($mesa->activa, 409, 'Esta mesa está desactivada.');

        $usuario = $request->user();

        $esAdministrador = $usuario->role === 'admin';

        $esMozoAsignado =
            $usuario->role === 'mozo' &&
            (int) $mesa->mozo_id === (int) $usuario->id;

        abort_unless(
            $esAdministrador || $esMozoAsignado,
            403,
            'Esta mesa no está asignada a tu usuario.'
        );
    }
}