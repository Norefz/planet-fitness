<?php

namespace App\Http\Controllers\Mentor;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutProgram;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class WorkoutExerciseController extends Controller
{
    public function __construct(private CloudinaryService $cloudinary)
    {
    }

    public function videoUploadSignature(WorkoutProgram $program): JsonResponse
    {
        $this->authorizeOwner($program);

        return response()->json($this->cloudinary->createVideoUploadSignature((string) Auth::id()));
    }

    /**
     * CREATE — tambahkan satu jenis latihan baru ke dalam program.
     */
    public function store(Request $request, WorkoutProgram $program): RedirectResponse
    {
        $this->authorizeOwner($program);

        $validated = $this->validateExercise($request);
        $uploadedVideo = $validated['uploaded_video'] ?? null;
        unset($validated['uploaded_video']);

        if ($uploadedVideo) {
            try {
                $uploaded = $this->cloudinary->verifyVideoUploadResponse($uploadedVideo, (string) Auth::id());
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['uploaded_video' => $exception->getMessage()]);
            }
            $validated['video_url']       = $uploaded['url'];
            $validated['video_public_id'] = $uploaded['public_id'];
        }

        $validated['workout_program_id'] = $program->id;
        $validated['order_index'] = (int) $program->exercises()->max('order_index') + 1;

        WorkoutExercise::create($validated);

        return redirect()
            ->route('mentor.programs.edit', $program)
            ->with('success', 'Latihan "' . $validated['name'] . '" berhasil ditambahkan.');
    }

    /**
     * UPDATE — perbarui detail satu jenis latihan.
     */
    public function update(Request $request, WorkoutProgram $program, WorkoutExercise $exercise): RedirectResponse
    {
        $this->authorizeExercise($program, $exercise);

        $validated = $this->validateExercise($request);
        $uploadedVideo = $validated['uploaded_video'] ?? null;
        unset($validated['uploaded_video']);

        $oldPublicId = null;

        if ($uploadedVideo) {
            $oldPublicId = $exercise->video_public_id;

            try {
                $uploaded = $this->cloudinary->verifyVideoUploadResponse($uploadedVideo, (string) Auth::id());
            } catch (\RuntimeException $exception) {
                throw ValidationException::withMessages(['uploaded_video' => $exception->getMessage()]);
            }
            $validated['video_url']       = $uploaded['url'];
            $validated['video_public_id'] = $uploaded['public_id'];
        }

        $exercise->update($validated);

        // Hapus video lama dari Cloudinary setelah video baru berhasil disimpan
        if ($oldPublicId) {
            $this->cloudinary->deleteVideo($oldPublicId);
        }

        return redirect()
            ->route('mentor.programs.edit', $program)
            ->with('success', 'Latihan "' . $exercise->name . '" berhasil diperbarui.');
    }

    /**
     * DELETE — hapus satu jenis latihan dari program.
     */
    public function destroy(WorkoutProgram $program, WorkoutExercise $exercise): RedirectResponse
    {
        $this->authorizeExercise($program, $exercise);

        $name = $exercise->name;
        $publicId = $exercise->video_public_id;

        $exercise->delete();

        if ($publicId) {
            $this->cloudinary->deleteVideo($publicId);
        }

        return redirect()
            ->route('mentor.programs.edit', $program)
            ->with('success', 'Latihan "' . $name . '" berhasil dihapus.');
    }

    /**
     * Tukar urutan tampil dengan latihan tetangganya (naik/turun) — reordering
     * ringan tanpa perlu drag-and-drop/JS tambahan.
     */
    public function move(Request $request, WorkoutProgram $program, WorkoutExercise $exercise): RedirectResponse
    {
        $this->authorizeExercise($program, $exercise);

        $direction = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];

        $neighbor = $direction === 'up'
            ? $program->exercises()->where('order_index', '<', $exercise->order_index)->orderByDesc('order_index')->first()
            : $program->exercises()->where('order_index', '>', $exercise->order_index)->orderBy('order_index')->first();

        if ($neighbor) {
            [$a, $b] = [$exercise->order_index, $neighbor->order_index];
            $exercise->update(['order_index' => $b]);
            $neighbor->update(['order_index' => $a]);
        }

        return redirect()->route('mentor.programs.edit', $program);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function validateExercise(Request $request): array
    {
        return $request->validate([
            'name'             => ['required', 'string', 'max:150'],
            'description'      => ['nullable', 'string', 'max:1000'],
            'uploaded_video' => ['nullable', 'array'],
            'uploaded_video.public_id' => ['required_with:uploaded_video', 'string', 'max:255'],
            'uploaded_video.version' => ['required_with:uploaded_video', 'integer', 'min:1'],
            'uploaded_video.format' => ['required_with:uploaded_video', 'in:mp4,mov,avi,webm,mkv'],
            'uploaded_video.signature' => ['required_with:uploaded_video', 'string', 'size:40'],
            'uploaded_video.secure_url' => ['required_with:uploaded_video', 'url', 'max:2048'],
            'uploaded_video.timestamp' => ['required_with:uploaded_video', 'integer', 'min:1'],
            'uploaded_video.upload_ticket' => ['required_with:uploaded_video', 'string', 'size:64'],
            'sets'             => ['nullable', 'integer', 'min:1', 'max:99'],
            'reps'             => ['nullable', 'integer', 'min:1', 'max:999'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
            'rest_seconds'     => ['nullable', 'integer', 'min:0', 'max:600'],
        ]);
    }

    private function authorizeOwner(WorkoutProgram $program): void
    {
        /** @var User $user */
        $user = Auth::user();
        abort_unless($program->mentor_id === $user->mentorProfile()->id, 403, 'Kamu tidak memiliki akses ke program ini.');
    }

    private function authorizeExercise(WorkoutProgram $program, WorkoutExercise $exercise): void
    {
        $this->authorizeOwner($program);
        abort_unless($exercise->workout_program_id === $program->id, 404);
    }
}
