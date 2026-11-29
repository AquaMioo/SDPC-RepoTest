<?php

namespace Database\Seeders;

use App\Enums\SkillType;
use App\Models\Barangay;
use App\Models\Course;
use App\Models\Location;
use App\Models\School;
use App\Models\Skill;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Seeds the lookup data the posting form and recruit filters read from.
 *
 * Idempotent, so it can be re-run as the taxonomy grows without duplicating
 * rows or detaching anything already linked to a project.
 */
class ClientModuleTaxonomySeeder extends Seeder
{
    /**
     * Practices postings ask for that are not technologies, so a student's
     * Skills card does not offer them.
     *
     * System Analysis left this list on 2026-11-29: capstone teams do that
     * work, so students may claim it (see the add_capstone_skills migration).
     *
     * @var list<string>
     */
    private const NOT_TECHNOLOGIES = [
        'Technical Writing', 'Quality Assurance', 'Project Management', 'Forecasting',
    ];

    /**
     * Slugs written out where Str::slug would collide: C, C++ and C# all
     * reduce to "c", which C# holds.
     *
     * @var array<string, string>
     */
    private const SKILL_SLUGS = [
        'C' => 'c-language',
        'C++' => 'c-plus-plus',
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->seedSkills();
        $this->seedSchools();
        $this->seedCourses();
        $this->seedLocations();
    }

    /**
     * Seed the places a business profile can name.
     *
     * San Jose Del Monte, Bulacan only: that is the area the platform serves,
     * so it is the only province and city the business contacts form offers
     * and the only pair validation accepts. The rest of Bulacan used to be
     * listed too; the 2026_09_16 migration removed those rows, because this
     * method only ever adds. Widening the scope means adding to this list.
     *
     * "San Jose Del Monte" is spelled the way the seeded profiles already spell
     * it, so the businesses that exist keep validating against this list.
     */
    protected function seedLocations(): void
    {
        $served = [
            'Bulacan' => ['San Jose Del Monte'],
        ];

        foreach ($served as $province => $cities) {
            foreach ($cities as $city) {
                Location::updateOrCreate(
                    ['slug' => Str::slug($province.'-'.$city)],
                    ['province' => $province, 'city' => $city],
                );
            }
        }

        $this->seedBarangays();
    }

    /**
     * Seed the barangays of San Jose Del Monte.
     *
     * VERIFY THIS LIST against the city's own roster before anyone relies on
     * it. San Jose Del Monte has 59 barangays; the names below were written
     * from general knowledge rather than copied from an official source, so
     * treat spellings and completeness as unconfirmed. It is one array —
     * correcting it and re-running this seeder is the whole fix.
     */
    protected function seedBarangays(): void
    {
        $sanJoseDelMonte = Location::firstWhere([
            'province' => 'Bulacan',
            'city' => 'San Jose Del Monte',
        ]);

        if ($sanJoseDelMonte === null) {
            return;
        }

        $barangays = [
            'Assumption', 'Bagong Buhay I', 'Bagong Buhay II', 'Bagong Buhay III',
            'Citrus', 'Ciudad Real', 'Dulong Bayan', 'Fatima I', 'Fatima II',
            'Fatima III', 'Fatima IV', 'Fatima V', 'Francisco Homes–Guijo',
            'Francisco Homes–Mulawin', 'Francisco Homes–Narra',
            'Francisco Homes–Yakal', 'Gaya-Gaya', 'Graceville', 'Gumaoc Central',
            'Gumaoc East', 'Gumaoc West', 'Kaybanban', 'Kaypian', 'Lawang Pari',
            'Maharlika', 'Minuyan I', 'Minuyan II', 'Minuyan III', 'Minuyan IV',
            'Minuyan V', 'Minuyan Proper', 'Muzon', 'Paradise III', 'Poblacion',
            'Poblacion I', 'San Manuel', 'San Martin I', 'San Martin II',
            'San Martin III', 'San Martin IV', 'San Pedro', 'San Rafael I',
            'San Rafael II', 'San Rafael III', 'San Rafael IV', 'San Rafael V',
            'San Roque', 'Santa Cruz I', 'Santa Cruz II', 'Santa Cruz III',
            'Santa Cruz IV', 'Santa Cruz V', 'Santo Cristo', 'Santo Niño I',
            'Santo Niño II', 'Sapang Palay Proper', 'Tungkong Mangga',
        ];

        foreach ($barangays as $name) {
            Barangay::updateOrCreate(
                ['slug' => Str::slug('sjdm-'.$name)],
                ['location_id' => $sanJoseDelMonte->id, 'name' => $name],
            );
        }
    }

    /**
     * Seed the skill taxonomy across all four types.
     *
     * Everything here is a technology a student may claim, except the few
     * practices in NOT_TECHNOLOGIES, which postings and the matching
     * vocabulary still use. See the is_technology migration.
     */
    protected function seedSkills(): void
    {
        $skills = [
            SkillType::Language->value => [
                'PHP', 'JavaScript', 'TypeScript', 'Python', 'Java',
                'C#', 'Kotlin', 'Swift', 'Dart', 'Go',
                'HTML', 'CSS', 'C', 'C++', 'Ruby', 'Rust', 'R', 'SQL',
                'Java (Android)', 'C# (Unity)', 'Embedded C/C++', 'MicroPython',
            ],
            SkillType::Framework->value => [
                'Laravel', 'React', 'Vue', 'Next.js', 'Livewire',
                'Django', 'Flask', 'Spring Boot', 'Flutter', 'React Native',
                '.NET', 'Tailwind CSS',
                'Node.js', 'Express', 'Angular', 'Bootstrap', 'jQuery', 'Unity',
                'Inertia.js', 'ASP.NET', 'WordPress', 'Ionic', 'WinForms', 'WPF', 'Electron',
                'Unreal Engine', 'Godot', 'ARCore', 'ARKit', 'Vuforia', 'WebXR', 'OpenXR', 'Three.js',
                'OpenCV', 'TensorFlow', 'PyTorch', 'Scikit-learn', 'Pandas',
            ],
            SkillType::Database->value => [
                'MySQL', 'PostgreSQL', 'SQLite', 'MongoDB',
                'Firebase', 'Redis', 'Microsoft SQL Server',
                'Oracle Database', 'Supabase',
            ],
            SkillType::General->value => [
                'UI/UX Design', 'System Analysis', 'Technical Writing',
                'Quality Assurance', 'Project Management', 'Forecasting',
                'Data Analytics', 'API Integration', 'Payment Integration',
                'Deployment & DevOps',
                'Git', 'GitHub', 'Docker', 'Linux', 'AWS', 'Azure',
                'Google Cloud', 'Figma', 'REST APIs',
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

        foreach ($skills as $type => $names) {
            foreach ($names as $name) {
                Skill::updateOrCreate(
                    ['slug' => self::SKILL_SLUGS[$name] ?? Str::slug($name)],
                    [
                        'name' => $name,
                        'type' => $type,
                        'is_technology' => ! in_array($name, self::NOT_TECHNOLOGIES, true),
                    ],
                );
            }
        }
    }

    /**
     * Seed the schools students enrol at.
     *
     * Placeholder institutions and a placeholder city, so a public repository
     * does not carry a real campus list. Replace with the real values in your
     * own environment before demoing.
     */
    protected function seedSchools(): void
    {
        /*
         * Name => the email domain that school issues, or null.
         *
         * A domain is what lets a student prove enrolment by reading back a
         * code — see SchoolEmailVerifier — so only real ones belong here. The
         * sample schools below are placeholders with invented names, and
         * giving them invented domains would put a verification route behind
         * an address nobody can hold. They stay null, which simply means that
         * route is not offered for them.
         *
         * An administrator adds the rest; the column exists so that does not
         * need a deploy.
         */
        $schools = [
            'STI College San Jose Del Monte' => 'sjdelmonte.sti.edu.ph',
            'City College of Technology' => null,
            'Northgate Institute of Technology' => null,
            'Riverside Polytechnic College' => null,
            'St. Andrew College' => null,
            'Metro State University — Main Campus' => null,
            'Central Computer College' => null,
        ];

        foreach ($schools as $name => $domain) {
            School::updateOrCreate(
                ['slug' => Str::slug($name)],
                ['name' => $name, 'city' => 'Sample City', 'domain' => $domain],
            );
        }
    }

    /**
     * Seed the courses the preferred-course filter offers.
     */
    protected function seedCourses(): void
    {
        $courses = [
            'BS Information Technology' => 'BSIT',
            'BS Computer Science' => 'BSCS',
            'BS Information Systems' => 'BSIS',
            'BS Computer Engineering' => 'BSCpE',
            'BS Entertainment and Multimedia Computing' => 'BSEMC',
            'Associate in Computer Technology' => 'ACT',
        ];

        foreach ($courses as $name => $abbreviation) {
            Course::updateOrCreate(
                ['slug' => Str::slug($name)],
                ['name' => $name, 'abbreviation' => $abbreviation],
            );
        }
    }
}
