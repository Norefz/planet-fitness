<?php

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\Member;
use App\Models\Mentor;
use App\Models\User;
use App\Models\WorkoutEnrollment;
use App\Models\WorkoutExercise;
use App\Models\WorkoutProgram;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeder demo untuk menguji halaman web Mentor (dashboard, CRUD program
 * latihan, manajemen konsultasi, dan statistik progres member) tanpa harus
 * menunggu modul Member selesai dikembangkan oleh anggota tim lain.
 *
 * Jalankan dengan: php artisan db:seed --class=MentorDemoSeeder
 */
class MentorDemoSeeder extends Seeder
{
    public function run(): void
    {
        // ─── Akun mentor demo (langsung aktif & terverifikasi) ─────────────
        $mentorUser = User::updateOrCreate(
            ['email' => 'mentor@planetfitness.test'],
            [
                'name'      => 'Rini Andini',
                'password'  => Hash::make('password'),
                'role'      => 'mentor',
                'is_active' => true,
            ]
        );

        $mentor = Mentor::updateOrCreate(
            ['user_id' => $mentorUser->id],
            [
                'full_name'      => 'Rini Andini',
                'bio'            => 'Pelatih kebugaran dengan fokus penurunan berat badan dan gaya hidup aktif.',
                'certification'  => 'ACE Certified Personal Trainer',
                'specialization' => 'Pelatih Kebugaran & Penurunan Berat Badan',
                'rating'         => 4.9,
                'is_verified'    => true,
            ]
        );

        // ─── Beberapa akun member demo untuk booking & progres program ──────
        $memberNames = [
            'Riko Dwi Saputra', 'Anita Nuraini', 'Bezaliel Hosana', 'Nathaniel Putra',
            'Erlangga Bintang', 'Donny Bernando', 'Salsabila Putri', 'Farrel Ahmad',
        ];
        $members = collect($memberNames)->map(function ($name, $i) {
            $email = 'member' . ($i + 1) . '@planetfitness.test';
            $user = User::firstOrCreate(['email' => $email], [
                'name'      => $name,
                'password'  => Hash::make('password'),
                'role'      => 'member',
                'is_active' => true,
            ]);

            return Member::firstOrCreate(
                ['user_id' => $user->id],
                ['full_name' => $name]
            );
        });

        // ─── Dua akun khusus untuk mendemokan alur membership member. ───────
        $demoMemberAccounts = [
            [
                'name' => 'Demo Member Belum Bayar',
                'email' => 'member.demo.unpaid@planetfitness.test',
                'subscription_type' => 'free',
                'subscription_expires_at' => null,
            ],
            [
                'name' => 'Demo Member Premium',
                'email' => 'member.demo.premium@planetfitness.test',
                'subscription_type' => 'premium',
                'subscription_expires_at' => now()->setDate(2037, 12, 31)->endOfDay(),
            ],
        ];

        foreach ($demoMemberAccounts as $account) {
            $demoUser = User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'password' => Hash::make('password'),
                    'role' => 'member',
                    'is_active' => true,
                ]
            );

            Member::updateOrCreate(
                ['user_id' => $demoUser->id],
                [
                    'full_name' => $account['name'],
                    'subscription_type' => $account['subscription_type'],
                    'subscription_expires_at' => $account['subscription_expires_at'],
                ]
            );
        }

        // ─── Program latihan contoh ──────────────────────────────────────────
        $programDefinitions = [
            'Full Body Fat Burn' => [
                'category' => 'Fat Burn', 'level' => 'menengah', 'status' => 'published',
                'duration_weeks' => 6, 'sessions_per_week' => 4,
                'description' => 'Program latihan seluruh tubuh untuk meningkatkan kebugaran dan membantu pembakaran kalori. Kombinasi gerakan kekuatan dan kardio dengan pilihan intensitas yang bisa disesuaikan.',
            ],
            'Hypertrophy Strength Builder' => [
                'category' => 'Kekuatan', 'level' => 'lanjutan', 'status' => 'published',
                'duration_weeks' => 8, 'sessions_per_week' => 4,
                'description' => 'Program pembentukan otot dengan fokus pada teknik gerakan, kontrol repetisi, dan progres beban bertahap. Gunakan beban yang tetap memungkinkan postur terjaga.',
            ],
            'Core Stability 21 Hari' => [
                'category' => 'Core', 'level' => 'pemula', 'status' => 'published',
                'duration_weeks' => 3, 'sessions_per_week' => 3,
                'description' => 'Latihan bertahap untuk memperkuat otot inti, meningkatkan kontrol tubuh, dan mendukung postur yang stabil saat bergerak maupun berolahraga.',
            ],
            'Lower Body Strength & Glutes' => [
                'category' => 'Kekuatan', 'level' => 'menengah', 'status' => 'published',
                'duration_weeks' => 6, 'sessions_per_week' => 3,
                'description' => 'Program penguatan paha dan glute dengan gerakan dominan pinggul dan lutut. Awali dengan beban ringan, jaga lutut searah jari kaki, lalu tingkatkan beban secara bertahap.',
            ],
            'Cardio Conditioning 4 Minggu' => [
                'category' => 'Kardio', 'level' => 'pemula', 'status' => 'published',
                'duration_weeks' => 4, 'sessions_per_week' => 3,
                'description' => 'Program interval kardio berdampak rendah hingga sedang untuk membangun stamina. Sesuaikan kecepatan dengan kemampuan dan ambil jeda saat napas belum pulih.',
            ],
        ];

        $programs = collect($programDefinitions)->map(function ($p, $title) use ($mentor) {
            return WorkoutProgram::updateOrCreate(
                ['mentor_id' => $mentor->id, 'title' => $title],
                array_merge($p, [
                    'title'        => $title,
                    'description'  => $p['description'],
                    'published_at' => $p['status'] === 'published' ? now()->subDays(7) : null,
                ])
            );
        });

        // ─── Empat materi latihan untuk setiap program. ─────────────────────
        $exerciseDefinitions = [
            'Full Body Fat Burn' => [
                ['name' => 'Bodyweight Squat', 'description' => 'Berdiri selebar bahu. Dorong pinggul ke belakang, tekuk lutut searah jari kaki, lalu berdiri kembali sambil menjaga dada tetap terbuka.', 'sets' => 3, 'reps' => 12, 'rest_seconds' => 45],
                ['name' => 'Incline Push-up', 'description' => 'Letakkan tangan pada bangku yang stabil. Turunkan dada ke arah tepi bangku dengan badan lurus, lalu dorong kembali. Semakin rendah tumpuan, semakin menantang.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 45],
                ['name' => 'Glute Bridge', 'description' => 'Berbaring dengan lutut ditekuk dan telapak kaki menapak. Kencangkan perut, dorong pinggul ke atas dengan kontraksi glute, lalu turunkan perlahan.', 'sets' => 3, 'reps' => 15, 'rest_seconds' => 30],
                ['name' => 'Marching Plank', 'description' => 'Mulai dari posisi plank tinggi dengan badan stabil. Angkat satu tangan menyentuh bahu berlawanan secara bergantian tanpa membiarkan pinggul bergoyang.', 'sets' => 3, 'duration_seconds' => 30, 'rest_seconds' => 45],
            ],
            'Hypertrophy Strength Builder' => [
                ['name' => 'Goblet Squat', 'description' => 'Pegang satu dumbbell di depan dada. Turunkan pinggul dengan punggung netral dan lutut mengikuti arah jari kaki, lalu berdiri dengan dorongan dari telapak kaki.', 'sets' => 4, 'reps' => 8, 'rest_seconds' => 90],
                ['name' => 'Dumbbell Floor Press', 'description' => 'Berbaring di lantai dengan dumbbell di sisi dada. Dorong beban ke atas tanpa mengunci siku secara keras, lalu turunkan sampai lengan atas menyentuh lantai dengan terkendali.', 'sets' => 4, 'reps' => 10, 'rest_seconds' => 90],
                ['name' => 'Dumbbell Romanian Deadlift', 'description' => 'Pegang dumbbell di depan paha. Dorong pinggul ke belakang dengan lutut sedikit ditekuk dan punggung netral, turunkan beban sampai regangan terasa di hamstring, lalu berdiri.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 90],
                ['name' => 'One-arm Dumbbell Row', 'description' => 'Sangga satu tangan pada bangku dan condongkan badan dengan punggung rata. Tarik dumbbell menuju pinggang, rapatkan tulang belikat, lalu turunkan perlahan.', 'sets' => 3, 'reps' => 12, 'rest_seconds' => 60],
            ],
            'Core Stability 21 Hari' => [
                ['name' => 'Dead Bug', 'description' => 'Berbaring telentang dengan pinggul dan lutut membentuk sudut 90 derajat. Jaga punggung bawah tetap menempel saat menurunkan lengan dan kaki berlawanan secara bergantian.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 30],
                ['name' => 'Bird Dog', 'description' => 'Mulai dengan posisi merangkak. Luruskan lengan dan kaki berlawanan sambil menjaga pinggul tetap sejajar, tahan sebentar, lalu ganti sisi.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 30],
                ['name' => 'Side Plank', 'description' => 'Tumpu pada satu siku dengan bahu berada tepat di atas siku. Angkat pinggul hingga tubuh membentuk garis lurus dan tahan tanpa memutar badan.', 'sets' => 3, 'duration_seconds' => 25, 'rest_seconds' => 30],
                ['name' => 'Glute Bridge March', 'description' => 'Tahan posisi glute bridge dengan pinggul terangkat. Angkat satu kaki beberapa sentimeter tanpa membiarkan pinggul turun, lalu ganti sisi secara bergantian.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 30],
            ],
            'Lower Body Strength & Glutes' => [
                ['name' => 'Reverse Lunge', 'description' => 'Langkahkan satu kaki ke belakang dan turunkan badan dengan kontrol. Jaga lutut depan searah jari kaki, dorong lantai untuk kembali berdiri, lalu ganti sisi.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 60],
                ['name' => 'Hip Thrust', 'description' => 'Sanggakan punggung atas pada bangku yang stabil, telapak kaki menapak. Dorong pinggul sampai badan sejajar, kencangkan glute di atas, lalu turunkan dengan perlahan.', 'sets' => 4, 'reps' => 12, 'rest_seconds' => 60],
                ['name' => 'Step-up', 'description' => 'Naik ke bangku atau pijakan kokoh dengan satu kaki. Dorong melalui tumit kaki yang berada di atas tanpa meloncat, lalu turun perlahan dan ganti sisi.', 'sets' => 3, 'reps' => 10, 'rest_seconds' => 60],
                ['name' => 'Calf Raise', 'description' => 'Berdiri tegak sambil berpegangan ringan untuk keseimbangan. Angkat tumit setinggi mungkin, tahan sebentar, lalu turunkan perlahan sampai betis meregang.', 'sets' => 3, 'reps' => 15, 'rest_seconds' => 45],
            ],
            'Cardio Conditioning 4 Minggu' => [
                ['name' => 'Low-impact Jumping Jack', 'description' => 'Langkahkan satu kaki ke samping sambil mengangkat kedua tangan, lalu kembali ke tengah dan ganti sisi. Jaga ritme nyaman tanpa lompatan.', 'sets' => 3, 'duration_seconds' => 40, 'rest_seconds' => 30],
                ['name' => 'Marching High Knees', 'description' => 'Berjalan di tempat sambil mengangkat lutut secara bergantian. Ayunkan lengan dengan rileks dan tingkatkan tempo hanya selama postur tetap stabil.', 'sets' => 3, 'duration_seconds' => 40, 'rest_seconds' => 30],
                ['name' => 'Step-back Mountain Climber', 'description' => 'Mulai dari plank tinggi. Langkahkan satu lutut ke arah dada lalu kembali, bergantian sisi dengan kontrol dan pinggul tetap sejajar.', 'sets' => 3, 'duration_seconds' => 30, 'rest_seconds' => 45],
                ['name' => 'Squat to Reach', 'description' => 'Lakukan squat pendek dengan pinggul ke belakang. Saat berdiri, raih tangan ke atas tanpa melengkungkan punggung, lalu ulangi pada tempo stabil.', 'sets' => 3, 'reps' => 12, 'rest_seconds' => 45],
            ],
        ];

        foreach ($exerciseDefinitions as $title => $exercises) {
            foreach ($exercises as $i => $ex) {
                WorkoutExercise::updateOrCreate(
                    ['workout_program_id' => $programs[$title]->id, 'name' => $ex['name']],
                    array_merge($ex, [
                        'video_url' => null,
                        'video_public_id' => null,
                        'order_index' => $i + 1,
                    ])
                );
            }
        }

        // Bersihkan URL lama dari run seeder sebelumnya untuk program demo ini.
        WorkoutExercise::whereIn('workout_program_id', $programs->pluck('id'))
            ->update(['video_url' => null, 'video_public_id' => null]);

        // ─── Progres member per program (WorkoutEnrollment) ─────────────────
        // Hanya program yang published yang realistis punya member terdaftar.
        // Campuran sengaja dibuat: ada yang hampir selesai, di tengah jalan,
        // baru mulai, dan yang macet (untuk menguji fitur "Perlu Perhatian").
        $fatBurn = $programs['Full Body Fat Burn'];
        $strength = $programs['Hypertrophy Strength Builder'];

        $enrollments = [
            // [program, member, progress, status, started_days_ago, last_activity_days_ago(null = belum pernah)]
            [$fatBurn,  $members[0], 100, 'completed', 45, 2],
            [$fatBurn,  $members[1],  82, 'active',    30, 1],
            [$fatBurn,  $members[2],  58, 'active',    24, 3],
            [$fatBurn,  $members[3],  35, 'active',    20, 10],   // perlu perhatian: 10 hari tidak aktif
            [$fatBurn,  $members[4],   8, 'active',     6, null], // perlu perhatian: belum pernah aktif sejak daftar
            [$strength, $members[1], 100, 'completed', 50, 5],
            [$strength, $members[5],  90, 'active',    35, 1],
            [$strength, $members[6],  62, 'active',    21, 2],
            [$strength, $members[7],  20, 'active',    14, 15],  // perlu perhatian: 15 hari tidak aktif
        ];

        foreach ($enrollments as [$program, $member, $progress, $status, $startedDaysAgo, $lastActivityDaysAgo]) {
            WorkoutEnrollment::firstOrCreate(
                ['workout_program_id' => $program->id, 'member_id' => $member->id],
                [
                    'progress_pct'     => $progress,
                    'status'           => $status,
                    'started_at'       => now()->subDays($startedDaysAgo),
                    'last_activity_at' => $lastActivityDaysAgo === null ? null : now()->subDays($lastActivityDaysAgo),
                    'completed_at'     => $status === 'completed' ? now()->subDays($lastActivityDaysAgo ?? 0) : null,
                ]
            );
        }

        // ─── Booking contoh: pending, confirmed, completed ──────────────────
        Booking::firstOrCreate(
            ['mentor_id' => $mentor->id, 'member_id' => $members[0]->id, 'scheduled_at' => now()->addDays(2)->setTime(16, 0)],
            ['topic' => 'Evaluasi Program Kekuatan', 'status' => 'pending']
        );

        Booking::firstOrCreate(
            ['mentor_id' => $mentor->id, 'member_id' => $members[1]->id, 'scheduled_at' => now()->addDays(1)->setTime(9, 0)],
            ['topic' => 'Konsultasi Penurunan Berat Badan', 'status' => 'pending']
        );

        Booking::firstOrCreate(
            ['mentor_id' => $mentor->id, 'member_id' => $members[2]->id, 'scheduled_at' => now()->addDays(3)->setTime(13, 0)],
            ['topic' => 'Konsultasi Rutin', 'status' => 'confirmed', 'meeting_url' => 'https://zoom.us/j/1234567890']
        );

        Booking::firstOrCreate(
            ['mentor_id' => $mentor->id, 'member_id' => $members[3]->id, 'scheduled_at' => now()->subDays(5)->setTime(10, 0)],
            ['topic' => 'Konsultasi Rencana Gizi', 'status' => 'completed', 'mentor_notes' => 'Progres baik, lanjutkan program minggu depan.']
        );

        $this->command?->info('Akun mentor demo: mentor@planetfitness.test / password');
        $this->command?->info('Member belum bayar: member.demo.unpaid@planetfitness.test / password');
        $this->command?->info('Member premium aktif: member.demo.premium@planetfitness.test / password');
    }
}
