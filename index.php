<?php
// --- CONFIG & DB CONNECTION ---
$db_host = 'localhost'; $db_user = 'root'; $db_pass = 'root'; $db_name = 'datagempabmkg';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) { die("Koneksi gagal: " . $e->getMessage()); }

// --- WEATHER ENGINE CLASS ---
class WeatherEngine {
    private $pdo;
    private $abai = ['apa', 'bagaimana', 'berapa', 'tampilkan', 'info', 'cek', 'di', 'pada', 'wilayah', 'cuaca', 'kondisi', 'saat', 'ini'];
    private $atribut_map = ['suhu' => 't', 'temperatur' => 't', 'kelembapan' => 'hu', 'kondisi' => 'weather_desc', 'cuaca' => 'weather_desc', 'angin' => 'ws', 'awan' => 'tcc', 'jarak' => 'vs_text'];
    private $waktu_map = ['besok' => '+1 day', 'malam' => '21:00:00', 'nanti' => '+6 hours'];
    public $tokens = [];
    public $final_query = ['location_code' => null, 'location_name' => '', 'attribute' => 'weather_desc', 'time_keyword' => 'saat ini'];

    public function __construct($pdo) { $this->pdo = $pdo; }

    public function process($prompt) {
        $prompt_clean = preg_replace('/[.,;?!]/', '', strtolower(trim($prompt))); 
        $words = explode(' ', $prompt_clean);
        $num_words = count($words);

        $found_location_full = "";
        $location_data = null;

        // Mencari Wilayah (N-Gram)
        for ($i = 3; $i >= 1; $i--) {
            for ($j = 0; $j <= $num_words - $i; $j++) {
                $chunk = implode(' ', array_slice($words, $j, $i));
                if (in_array($chunk, $this->abai) || strlen($chunk) < 3) continue;

                $stmt = $this->pdo->prepare("SELECT adm4_code, adm4_name FROM adm4 WHERE LOWER(adm4_name) = ? OR LOWER(adm4_name) LIKE ? LIMIT 1");
                $stmt->execute([$chunk, "%$chunk%"]);
                $res = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($res) {
                    $location_data = $res;
                    $found_location_full = strtolower($res['adm4_name']);
                    $this->setWilayah($res['adm4_code'], $res['adm4_name']);
                    break 2;
                }
            }
        }

        // Tokenisasi
        foreach ($words as $word) {
            if (empty($word)) continue;
            if ($found_location_full !== "" && strpos($found_location_full, $word) !== false) {
                $this->tokens[] = ['word' => $word, 'token' => 'LOCATION', 'label' => 'Wilayah: ' . $location_data['adm4_name']];
            } elseif (isset($this->atribut_map[$word])) {
                $this->final_query['attribute'] = $this->atribut_map[$word];
                $this->tokens[] = ['word' => $word, 'token' => 'ATTRIBUTE', 'label' => 'Data: ' . $word];
            } elseif (isset($this->waktu_map[$word])) {
                $this->final_query['time_keyword'] = $word;
                $this->tokens[] = ['word' => $word, 'token' => 'TIME', 'label' => 'Waktu'];
            } elseif (in_array($word, $this->abai)) {
                $this->tokens[] = ['word' => $word, 'token' => 'OPERATOR', 'label' => 'Kata Hubung'];
            } else {
                $this->tokens[] = ['word' => $word, 'token' => 'UNKNOWN', 'label' => '-'];
            }
        }
    }

    private function setWilayah($code, $name) {
        if (substr_count($code, '.') < 3) {
            $stmt = $this->pdo->prepare("SELECT adm4_code FROM adm4 WHERE adm4_code LIKE ? AND (LENGTH(adm4_code) - LENGTH(REPLACE(adm4_code, '.', ''))) = 3 LIMIT 1");
            $stmt->execute([$code . ".%"]);
            $sub = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->final_query['location_code'] = $sub ? $sub['adm4_code'] : $code;
        } else { $this->final_query['location_code'] = $code; }
        $this->final_query['location_name'] = $name;
    }

    public function fetchWeather() {
        if (!$this->final_query['location_code']) return ["error" => "Wilayah tidak ditemukan"];
        
        $url = "https://api.bmkg.go.id/publik/prakiraan-cuaca?adm4=" . $this->final_query['location_code'];
        $res = @file_get_contents($url);
        if (!$res) return ["error" => "Gagal mengambil data BMKG"];
        
        $data = json_decode($res, true);
        $lat = $data['data'][0]['lokasi']['lat'] ?? 0;
        $lon = $data['data'][0]['lokasi']['lon'] ?? 0;
        $p = $data['data'][0]['cuaca'][0][0];

        // Di dalam method fetchWeather()
        return [
            'result_text' => $this->generateResponse($p),
            'lat' => $lat,
            'lon' => $lon,
            'temp' => $p['t'], // Tambahkan ini
            'location_name' => $this->final_query['location_name'], // Tambahkan ini
            'weather_desc' => strtolower($p['weather_desc']),
            'tokens' => $this->tokens
        ];
    }

    private function generateResponse($p) {
        $loc = $this->final_query['location_name'];
        $time = $this->final_query['time_keyword'];
        $attr = $this->final_query['attribute'];
        switch ($attr) {
            case 't': return "Suhu di $loc $time adalah <u>{$p['t']}</u>°C.";
            case 'hu': return "Kelembapan di $loc $time adalah <u>{$p['hu']}</u>%.";
            case 'ws': return "Kecepatan angin di $loc $time sekitar <u>{$p['ws']}</u> km/jam.";
            case 'weather_desc': return "Cuaca di $loc $time terpantau <u>{$p['weather_desc']}</u>.";
            default: return "Prakiraan di $loc $time: <u>{$p['weather_desc']}</u>, suhu <u>{$p['t']}</u>°C.";
        }
    }
}

if (isset($_POST['prompt'])) {
    $engine = new WeatherEngine($pdo);
    $engine->process($_POST['prompt']);
    echo json_encode($engine->fetchWeather());
    exit;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Weather AI</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
        .chat-container::-webkit-scrollbar { width: 6px; }
        .chat-container::-webkit-scrollbar-thumb { background-color: #e2e8f0; border-radius: 10px; }
        .map-container { height: 200px; width: 100%; border-radius: 12px 12px 0 0; z-index: 1; }
        .weather-overlay { position: absolute; top: 10px; right: 10px; z-index: 1000; background: rgba(255, 255, 255, 0.9); padding: 10px; border-radius: 50%; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        @keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .animate-spin-slow { animation: spin 6s linear infinite; }
        @keyframes rain { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(5px); } }
        .animate-rain { animation: rain 1s ease-in-out infinite; }
        @keyframes cloud { 0%, 100% { transform: translateX(0); } 50% { transform: translateX(5px); } }
        .animate-cloud { animation: cloud 3s ease-in-out infinite; }
        /* Container Label Cuaca di Peta */
        .weather-tv-label {
            display: flex;
            align-items: center;
            gap: 5px;
            color: white;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.8); /* Agar teks terbaca di peta */
            white-space: nowrap;
            font-family: 'Arial', sans-serif;
        }

        .tv-temp {
            font-size: 1.5rem;
            font-weight: 800;
        }

        .tv-city {
            font-size: 1rem;
            font-weight: 600;
            text-transform: uppercase;
            border-bottom: 2px solid white;
        }

        /* Hilangkan background default Leaflet */
        .leaflet-div-icon {
            background: transparent !important;
            border: none !important;
        }

        /* Gaya Label TV di Tengah Peta */
        .tv-label-wrapper {
            display: flex;
            align-items: center;
            gap: 12px;
            color: white;
            text-shadow: 2px 2px 8px rgba(0,0,0,1); /* Bayangan hitam pekat */
            pointer-events: none;
            width: 300px;
        }

        .tv-city-text {
            font-size: 1.1rem;
            font-weight: 800;
            text-transform: uppercase;
            border-bottom: 2px solid white; /* Garis bawah putih */
            padding-bottom: 2px;
            letter-spacing: 0.5px;
            line-height: 1;
        }

        .tv-temp-text {
            font-size: 2rem;
            font-weight: 900;
            margin-top: 5px;
            line-height: 1;
        }

        /* Hilangkan kotak putih bawaan leaflet */
        .leaflet-div-icon {
            background: transparent !important;
            border: none !important;
        }
    </style>
</head>
<body class="flex flex-col h-screen bg-slate-50">

    <header class="p-4 flex justify-center items-center gap-3 sticky top-0 z-50">
        <div class="bg-sky-600 p-2 rounded-lg text-white shadow-lg"><i class="fas fa-cloud-sun text-xl"></i></div>
        <h1 class="text-xl font-bold text-gray-800">Mesin Penerjemah Cuaca</h1>
    </header>

    <main id="chatWindow" class="flex-1 overflow-y-auto p-4 px-80 space-y-6 chat-container">
        <div class="flex justify-start">
            <div class="max-w-[80%] bg-white border rounded-2xl p-4 shadow-sm text-gray-700 rounded-tl-none">
                Halo! Tanyakan cuaca wilayah manapun di Indonesia. <br>
                <span class="italic text-sky-600 text-sm">Contoh: "Bagaimana cuaca di Jakarta Barat besok?"</span>
            </div>
        </div>
    </main>

    <footer class="p-4 mb-5 bg-transparent">
        <div class="max-w-6xl mx-auto">
            <form id="chatForm" class="flex items-end gap-2 rounded-2xl p-2 border focus-within:border-sky-400 focus-within:bg-white transition-all shadow-inner">
                <textarea id="userInput" rows="1" class="flex-1 bg-transparent border-none focus:ring-0 focus:outline-none p-2 resize-none text-gray-700 overflow-hidden" placeholder="Ketik pesan..." required></textarea>
                <button type="submit" class="bg-sky-600 hover:bg-sky-700 text-white w-10 h-10 rounded-xl flex items-center justify-center shadow-lg transition-transform active:scale-90"><i class="fas fa-paper-plane"></i></button>
            </form>
        </div>
    </footer>

    <script>
        const chatForm = document.getElementById('chatForm');
        const userInput = document.getElementById('userInput');
        const chatWindow = document.getElementById('chatWindow');

        userInput.addEventListener('input', function() {
            this.style.height = 'auto';
            this.style.height = (this.scrollHeight) + 'px';
        });

        userInput.addEventListener('keydown', (e) => {
            if(e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); chatForm.dispatchEvent(new Event('submit')); }
        });

        chatForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const prompt = userInput.value.trim();
            if (!prompt) return;

            appendMessage('user', prompt);
            userInput.value = '';
            userInput.style.height = 'auto';

            const loadingId = appendMessage('bot', '<i class="fas fa-circle-notch animate-spin"></i> Sedang berpikir...');

            const formData = new FormData();
            formData.append('prompt', prompt);

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                updateBotMessage(loadingId, data);
            } catch (err) {
                document.getElementById(loadingId).innerText = "Terjadi kesalahan saat memproses data.";
            }
        });

        function appendMessage(sender, text) {
            const id = 'msg-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
            const isUser = sender === 'user';
            const html = `
                <div class="flex ${isUser ? 'justify-end' : 'justify-start'} animate-fadeIn">
                    <div class="${isUser ? 'bg-sky-600 text-white rounded-tr-none' : 'bg-white border rounded-tl-none'} max-w-[85%] rounded-2xl shadow-sm overflow-hidden">
                        <div id="${id}" class="${isUser ? 'p-4' : ''}">${text}</div>
                    </div>
                </div>`;
            chatWindow.insertAdjacentHTML('beforeend', html);
            chatWindow.scrollTo({ top: chatWindow.scrollHeight, behavior: 'smooth' });
            return id;
        }

        function updateBotMessage(id, data) {
            const el = document.getElementById(id);
            if (data.error) { el.innerText = data.error; return; }

            const mapId = 'map-' + Date.now();
            
            // 1. Tentukan Icon (Gunakan ukuran lebih besar untuk di peta)
            let iconHtml = '';
            const desc = data.weather_desc || '';
            if (desc.includes('hujan')) iconHtml = '<i class="fas fa-cloud-showers-heavy text-sky-400 text-5xl animate-rain"></i>';
            else if (desc.includes('berawan')) iconHtml = '<i class="fas fa-cloud text-5xl animate-cloud"></i>';
            else if (desc.includes('cerah')) iconHtml = '<i class="fas fa-sun text-yellow-400 text-5xl animate-spin-slow"></i>';
            else iconHtml = '<i class="fas fa-cloud-sun text-orange-400 text-5xl"></i>';

            // 2. Render Struktur Card (Tetap Rapi)
            el.innerHTML = `
                <div class="flex flex-col overflow-hidden rounded-2xl rounded-tl-none border shadow-sm transition-all text-gray-700">
                    <!-- Peta Satelit -->
                    <div class="relative h-64 w-full">
                        <div id="${mapId}" class="h-full w-full" style="filter: saturate(1.3) brightness(0.9);"></div>
                    </div>

                    <!-- Deskripsi Teks di Bawah Peta -->
                    <div class="p-5 mr-20">
                        <div class="text-sm leading-relaxed">
                            ${data.result_text}
                        </div>
                    </div>

                    <!-- Detail Analisis (Collapsible) -->
                    <div class="px-5 pb-5">
                        <details class="group border-t border-slate-800 pt-4">
                            <summary class="flex cursor-pointer items-center justify-between text-[10px] uppercase tracking-widest text-slate-500 hover:text-sky-400">
                                <span>Detail Analisis (NLP Tokens)</span>
                                <i class="fas fa-chevron-down text-[8px] transition-transform group-open:rotate-180"></i>
                            </summary>
                            <div class="mt-4 grid grid-cols-2 gap-2">
                                ${data.tokens.map(t => `
                                    <div class="rounded-lg p-2 border border-slate-700/50">
                                        <div class="text-[10px] font-bold text-sky-400">${t.word}</div>
                                        <div class="text-[8px] uppercase">${t.token}: ${t.label}</div>
                                    </div>
                                `).join('')}
                            </div>
                        </details>
                    </div>
                </div>
            `;

            // 3. Inisialisasi Peta Satelit
            const map = L.map(mapId, { 
                zoomControl: false, 
                attributionControl: false 
            }).setView([data.lat, data.lon], 11);

            L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}').addTo(map);

            // 4. BUAT LABEL TV (Marker Custom)
            // Menampilkan: ICON | NAMA KOTA (Underline) | SUHU
            const tvIcon = L.divIcon({
                html: `
                    <div class="tv-label-wrapper">
                        <div class="drop-shadow-2xl">${iconHtml}</div>
                        <div class="flex flex-col">
                            <span class="tv-city-text">${data.location_name}</span>
                            <span class="tv-temp-text">${data.temp}°</span>
                        </div>
                    </div>`,
                iconSize: [300, 70],
                iconAnchor: [50, 35] // Mengatur agar posisi label pas di titik koordinat
            });

            L.marker([data.lat, data.lon], { icon: tvIcon }).addTo(map);

            // Refresh ukuran peta agar tidak bug
            setTimeout(() => { 
                map.invalidateSize(); 
                chatWindow.scrollTo({ top: chatWindow.scrollHeight, behavior: 'smooth' });
            }, 200);
        }
    </script>

    <style>
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        .animate-fadeIn { animation: fadeIn 0.3s ease-out forwards; }
    </style>
</body>
</html>