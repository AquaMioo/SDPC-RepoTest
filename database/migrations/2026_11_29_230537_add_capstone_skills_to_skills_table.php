<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Skills card grows to cover every kind of capstone, not only web work.
 *
 * Until now a student building an IoT device, an AR app, a game or a machine
 * learning model had nothing on the list to say so: the catalogue stopped at
 * web frameworks and a few tools. This adds the hardware, 3D, AI, security,
 * desktop, mobile, cloud and testing skills, deduplicated against what was
 * already there (Vue, Express, Azure, Google Cloud, Oracle Database, REST APIs,
 * Git and GitHub already cover their longer spellings).
 *
 * System Analysis becomes something a student may claim. It was taken off
 * profiles on 2026-09-22 as a practice rather than a technology; it is back on
 * the student list because capstone teams do that work and clients ask for it.
 *
 * The lists are written out here rather than read from the seeder, so a later
 * change to the seeder cannot change what this migration did.
 */
return new class extends Migration
{
    /**
     * The skills this migration adds, by type.
     *
     * @var array<string, list<string>>
     */
    private const ADDED = [
        'language' => ['Java (Android)', 'C# (Unity)', 'Embedded C/C++', 'MicroPython'],
        'framework' => [
            'Inertia.js', 'ASP.NET', 'WordPress', 'Ionic', 'WinForms', 'WPF', 'Electron',
            'Unreal Engine', 'Godot', 'ARCore', 'ARKit', 'Vuforia', 'WebXR', 'OpenXR', 'Three.js',
            'OpenCV', 'TensorFlow', 'PyTorch', 'Scikit-learn', 'Pandas',
        ],
        'general' => [
            'Android Studio', 'GraphQL', 'WebSockets',
            'Arduino', 'ESP32', 'ESP8266', 'Raspberry Pi', 'MQTT', 'Sensors & Actuators',
            'PCB / Circuit Prototyping', 'Serial / Bluetooth / LoRa Communication',
            'AR/VR', 'Blender', '3D Modeling', 'WebGL',
            'Machine Learning', 'Deep Learning', 'Natural Language Processing (NLP)', 'Computer Vision',
            'Predictive Modeling', 'LLM / Gemini API Integration', 'OCR',
            'CI/CD', 'Nginx', 'Cloudflare',
            'Network Security', 'Penetration Testing', 'OWASP', 'Encryption & Auth (OAuth / 2FA)',
            'Linux Administration', 'Cisco Networking',
            'Wireframing', 'Manual Testing', 'Automated Testing', 'Playwright / Cypress', 'Agile / Scrum',
        ],
    ];

    /**
     * Practices that become claimable, by slug.
     *
     * @var list<string>
     */
    private const NOW_CLAIMABLE = ['system-analysis'];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $now = Carbon::now();

        foreach (self::ADDED as $type => $names) {
            foreach ($names as $name) {
                $slug = Str::slug($name);

                /* A student may already have typed it on a portfolio piece; claim that row rather than a second one. */
                $existing = DB::table('skills')->where('name', $name)->orWhere('slug', $slug)->first();

                if ($existing !== null) {
                    DB::table('skills')->where('id', $existing->id)->update([
                        'is_technology' => true,
                        'type' => $type,
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                DB::table('skills')->insert([
                    'name' => $name,
                    'slug' => $slug,
                    'type' => $type,
                    'is_technology' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        DB::table('skills')
            ->whereIn('slug', self::NOW_CLAIMABLE)
            ->update(['is_technology' => true, 'updated_at' => $now]);
    }

    /**
     * Reverse the migrations.
     *
     * System Analysis comes back off the student list, which takes it off
     * profiles the way the 2026-09-22 migration did. An added skill is deleted
     * only when nothing uses it: a profile, a posting or a portfolio piece that
     * claims one keeps it, so rolling back never strips a student's skills.
     */
    public function down(): void
    {
        $slugs = collect(self::ADDED)->flatten()->map(fn (string $name): string => Str::slug($name));

        DB::table('skills')
            ->whereIn('slug', $slugs)
            ->whereNotIn('id', DB::table('skill_student_profile')->select('skill_id'))
            ->whereNotIn('id', DB::table('project_skill')->select('skill_id'))
            ->whereNotIn('id', DB::table('portfolio_item_skill')->select('skill_id'))
            ->delete();

        $claimable = DB::table('skills')->whereIn('slug', self::NOW_CLAIMABLE)->pluck('id');

        DB::table('skills')->whereIn('id', $claimable)->update(['is_technology' => false]);
        DB::table('skill_student_profile')->whereIn('skill_id', $claimable)->delete();
    }
};
