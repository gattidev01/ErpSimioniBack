<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrdemServico;
use App\Models\OsFoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Fotos da vistoria de entrada da OS */
class OsFotoController extends Controller
{
    private const LADO_MAX = 1600;

    private const MAX_POR_OS = 30;

    public function store(Request $request, OrdemServico $ordem): JsonResponse
    {
        $this->autorizar($request, $ordem);
        $request->validate([
            'foto' => ['required', 'file', 'max:10240', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp'],
            'legenda' => ['nullable', 'string', 'max:120'],
        ], ['foto.mimes' => 'Envie uma foto PNG, JPG ou WEBP.', 'foto.max' => 'Foto muito grande (máximo 10 MB).']);

        if ($ordem->fotos()->count() >= self::MAX_POR_OS) {
            throw ValidationException::withMessages(['foto' => 'Limite de '.self::MAX_POR_OS.' fotos por OS.']);
        }

        $caminho = "os-fotos/{$ordem->id}/".Str::uuid7().'.jpg';
        Storage::disk('local')->put($caminho, $this->regravar($request->file('foto')->getRealPath()));

        $foto = $ordem->fotos()->create([
            'arquivo' => $caminho,
            'legenda' => trim((string) $request->input('legenda', '')),
            'user_id' => $request->user()->id,
        ]);

        return response()->json($foto, 201);
    }

    public function show(Request $request, OrdemServico $ordem, OsFoto $foto): Response
    {
        $this->autorizar($request, $ordem);
        abort_unless($foto->os_id === $ordem->id, 404);

        return response(Storage::disk('local')->get($foto->arquivo), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function destroy(Request $request, OrdemServico $ordem, OsFoto $foto): JsonResponse
    {
        $this->autorizar($request, $ordem);
        abort_unless($foto->os_id === $ordem->id, 404);
        $foto->delete();

        return response()->json(null, 204);
    }

    /** Mecânico só mexe nas fotos das OS atribuídas a ele */
    private function autorizar(Request $request, OrdemServico $ordem): void
    {
        $user = $request->user();
        if ($user->ehMecanico() && (! $user->funcionario_id || $ordem->mecanico_id !== $user->funcionario_id)) {
            abort(403, 'Esta OS não está atribuída a você.');
        }
    }

    /**
     * Redimensiona e regrava como JPEG com GD. Descarta metadados (inclusive a localização GPS
     * que o celular grava) e qualquer conteúdo que não seja pixel. Respeita a orientação da câmera.
     */
    private function regravar(string $arquivo): string
    {
        $origem = @imagecreatefromstring((string) file_get_contents($arquivo));
        if (! $origem) {
            throw ValidationException::withMessages(['foto' => 'Não foi possível ler a imagem.']);
        }

        $exif = function_exists('exif_read_data') ? @exif_read_data($arquivo) : false;
        $rot = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($rot !== 0) {
            $girada = imagerotate($origem, $rot, 0);
            if ($girada) {
                imagedestroy($origem);
                $origem = $girada;
            }
        }

        $w = imagesx($origem);
        $h = imagesy($origem);
        $escala = min(1, self::LADO_MAX / max($w, $h));
        $nw = max(1, (int) round($w * $escala));
        $nh = max(1, (int) round($h * $escala));

        $destino = imagecreatetruecolor($nw, $nh);
        imagefill($destino, 0, 0, imagecolorallocate($destino, 255, 255, 255)); // PNG transparente vira fundo branco
        imagecopyresampled($destino, $origem, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($destino, null, 82);
        $jpg = (string) ob_get_clean();
        imagedestroy($origem);
        imagedestroy($destino);

        return $jpg;
    }
}
