<?php
//sesuaikan ini
$db_host = 'localhost'; $db_user = 'root'; $db_pass = 'root'; $db_name = 'datagempabmkg';
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) { die("Koneksi gagal: " . $e->getMessage()); }

class WeatherEngine {
    private $pdo;
    private $abai = ['apa', 'bagaimana', 'berapa', 'tampilkan', 'info', 'cek', 'di', 'pada', 'wilayah', 'cuaca', 'kondisi', 'saat', 'ini'];
    private $atribut_map = ['suhu' => 't', 'temperatur' => 't', 'kelembapan' => 'hu', 'kondisi' => 'weather_desc', 'cuaca' => 'weather_desc', 'angin' => 'ws', 'awan' => 'tcc', 'jarak' => 'vs_text'];
    private $waktu_map = ['besok' => '+1 day', 'malam' => '21:00:00', 'nanti' => '+6 hours'];
    public $tokens = [];
    public $final_query = ['location_code' => null, 'location_name' => '', 'attribute' => null, 'time_keyword' => 'saat ini'];

    public function __construct($pdo) { $this->pdo = $pdo; }

    public function process($prompt) {
        $prompt_original = strtolower(trim($prompt));
        $prompt_clean = preg_replace('/[.,;?!]/', '', $prompt_original); 
        $words = explode(' ', $prompt_clean);
        $num_words = count($words);

        $found_location_full = "";
        $location_data = null;

        for ($i = 3; $i >= 1; $i--) {
            for ($j = 0; $j <= $num_words - $i; $j++) {
                $chunk = implode(' ', array_slice($words, $j, $i));
                
                if (in_array($chunk, $this->abai) || strlen($chunk) < 3) continue;

                $stmt = $this->pdo->prepare("
                    SELECT adm4_code, adm4_name
                    FROM adm4 
                    WHERE LOWER(adm4_name) = ? 
                    OR LOWER(adm4_name) LIKE ? 
                    ORDER BY LENGTH(adm4_name) DESC LIMIT 1
                ");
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

        foreach ($words as $index => $word) {
            if (empty($word)) continue;

            if ($found_location_full !== "" && strpos($found_location_full, $word) !== false) {
                $this->tokens[] = [
                    'word' => $word, 
                    'token' => 'LOCATION', 
                    'label' => 'Wilayah: ' . $location_data['adm4_name']
                ];
                continue;
            }

            if (isset($this->atribut_map[$word])) {
                $this->final_query['attribute'] = $this->atribut_map[$word];
                $this->tokens[] = ['word' => $word, 'token' => 'ATTRIBUTE', 'label' => 'Data: ' . $word];
                continue;
            }

            if (isset($this->waktu_map[$word])) {
                $this->final_query['time_keyword'] = $word;
                $this->tokens[] = ['word' => $word, 'token' => 'TIME', 'label' => 'Waktu'];
                continue;
            }

            if (in_array($word, $this->abai)) {
                $this->tokens[] = ['word' => $word, 'token' => 'OPERATOR', 'label' => 'Kata Hubung'];
                continue;
            }

            $this->tokens[] = ['word' => $word, 'token' => 'UNKNOWN', 'label' => '-'];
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
        if (!$this->final_query['location_code']) return "Maaf, saya tidak menemukan nama wilayah tersebut di database.";
        $url = "https://api.bmkg.go.id/publik/prakiraan-cuaca?adm4=" . $this->final_query['location_code'];
        $res = @file_get_contents($url);
        if (!$res) return "Gagal mengambil data dari BMKG.";
        $data = json_decode($res, true);
        $p = $data['data'][0]['cuaca'][0][0];
        
        $attr = $this->final_query['attribute'];
        $loc = $this->final_query['location_name'];
        $loc = strtolower($loc);
        $loc = ucwords($loc);
        $time = $this->final_query['time_keyword'];

        switch ($attr) {
            case 't': 
                return "Suhu di $loc $time adalah <u>{$p['t']}</u>°C.";
            case 'hu': 
                return "Kelembapan di $loc $time adalah <u>{$p['hu']}</u>%.";
            case 'ws': 
                return "Kecepatan angin di $loc $time sekitar <u>{$p['ws']}</u> km/jam.";
            case 'weather_desc': 
                return "Cuaca di $loc $time terpantau <u>{$p['weather_desc']}</u>.";
            case 'vs_text': 
                return "Jarak pandang di $loc $time adalah <u>" . $p['vs_text'] . "</u>.";
            default: 
                return "Prakiraan di $loc $time: <u>{$p['weather_desc']}</u>, suhu <u>{$p['t']}</u>°C.";
        }
    }
}

if (isset($_POST['prompt'])) {
    $engine = new WeatherEngine($pdo);
    $engine->process($_POST['prompt']);
    echo json_encode(['result' => $engine->fetchWeather(), 'tokens' => $engine->tokens]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mesin Penerjemah</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .chat-container::-webkit-scrollbar { width: 6px; }
        .chat-container::-webkit-scrollbar-thumb { background-color: #e2e8f0; border-radius: 10px; }
        body { background-color: #f8fafc; }
    </style>
</head>
<body class="flex flex-col h-screen">

    <header class="p-4 flex justify-center items-center gap-3 sticky top-0 z-10">
        <div class="bg-sky-600 p-2 rounded-lg text-white">
            <i class="fas fa-cloud-sun text-xl"></i>
        </div>
        <h1 class="text-xl font-bold text-gray-800 tracking-tight">Mesin Penerjemah Cuaca</h1>
    </header>

    <main id="chatWindow" class="flex-1 overflow-y-auto p-4 md:p-8 space-y-6 chat-container mx-80">
        <div class="flex justify-start">
            <div class="max-w-[80%] bg-white border rounded-2xl p-4 shadow-sm text-gray-700 rounded-tl-none">
                Halo! Saya Mesin Penerjemah Cuaca. Tanyakan saja seperti: <br>
                <span class="italic text-blue-400">"Bagaimana cuaca di Jakarta?"</span> atau <span class="italic text-blue-400">"Suhu Bandung besok"</span>
            </div>
        </div>
    </main>

    <footer class="p-4">
        <div class="max-w-4xl mx-auto relative">
            <form id="chatForm" class="flex items-end gap-2 bg-gray-100 rounded-2xl p-2 border focus-within:border-sky-400 transition-all">
                <textarea 
                    id="userInput"
                    rows="1"
                    class="flex-1 bg-transparent border-none focus:ring-0 focus:outline-none p-2 resize-none text-gray-700 overflow-hidden"
                    placeholder="Tulis pertanyaan cuaca..."
                    required></textarea>
                <button type="submit" class="bg-sky-600 hover:bg-sky-700 text-white w-10 h-10 rounded-xl flex items-center justify-center transition-all">
                    <i class="fas fa-paper-plane"></i>
                </button>
            </form>
            <p class="text-[10px] text-center text-gray-400 mt-2">Data real-time dari API BMKG Indonesia</p>
        </div>
    </footer>

    <script>
        const chatForm = document.getElementById('chatForm');
        const userInput = document.getElementById('userInput');
        const chatWindow = document.getElementById('chatWindow');

        userInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                chatForm.dispatchEvent(new Event('submit'));
            }
        });

        chatForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const prompt = userInput.value.trim();
            if (!prompt) return;

            userInput.value = '';
            userInput.style.height = 'auto';

            appendMessage('user', prompt);

            const loadingId = appendMessage('bot', '<i class="fas fa-circle-notch animate-spin"></i> Menganalisis kalimat...');

            const formData = new FormData();
            formData.append('prompt', prompt);

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                updateBotMessage(loadingId, data);
            } catch (err) {
                updateBotMessage(loadingId, { result: "Maaf, terjadi kesalahan koneksi server." });
            }
        });

        userInput.addEventListener('input', function() {
            this.style.height = 'auto';
            this.style.height = (this.scrollHeight) + 'px';
        });

        chatForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const prompt = userInput.value.trim();
            if (!prompt) return;

            appendMessage('user', prompt);
            userInput.value = '';
            userInput.style.height = 'auto';

            const loadingId = appendMessage('bot', '<i class="fas fa-circle-notch animate-spin"></i> Menganalisis kalimat...');

            const formData = new FormData();
            formData.append('prompt', prompt);

            try {
                const response = await fetch('', { method: 'POST', body: formData });
                const data = await response.json();
                
                updateBotMessage(loadingId, data);
            } catch (err) {
                updateBotMessage(loadingId, { result: "Maaf, terjadi kesalahan koneksi." });
            }
        });

        function appendMessage(sender, text) {
            const id = 'msg-' + Date.now() + '-' + Math.floor(Math.random() * 1000);
            const isUser = sender === 'user';
            
            const html = `
                <div class="flex ${isUser ? 'justify-end' : 'justify-start'} animate-fadeIn">
                    <div class="${isUser ? 'bg-white rounded-tr-none' : 'bg-white border rounded-tl-none'} max-w-[85%] rounded-2xl p-4 shadow-sm">
                        <!-- ID diletakkan di div pembungkus konten -->
                        <div id="${id}">${text}</div>
                    </div>
                </div>`;
                
            chatWindow.insertAdjacentHTML('beforeend', html);
            
            requestAnimationFrame(() => {
                chatWindow.scrollTo({ top: chatWindow.scrollHeight, behavior: 'smooth' });
            });
            
            return id;
        }

        function updateBotMessage(id, data) {
            const el = document.getElementById(id);
            let tokenHtml = '';
            
            if (data.tokens) {
                tokenHtml = `
                    <div class="mt-4 pt-3 border-t text-[10px] text-gray-400">
                        <details>
                            <summary class="cursor-pointer hover:text-sky-500 font-bold uppercase">Detail Analisis (NLP Tokens)</summary>
                            <div class="grid grid-cols-2 gap-2 mt-2 font-mono bg-gray-50 p-2 rounded">
                                ${data.tokens.map(t => `
                                    <div class="border-b pb-1">
                                        <span class="text-sky-600 font-bold">${t.word}</span><br>
                                        <span class="text-[9px]">${t.token}: ${t.label}</span>
                                    </div>
                                `).join('')}
                            </div>
                        </details>
                    </div>`;
            }

            el.innerHTML = `
                <div class="text-lg font-medium">${data.result}</div>
                ${tokenHtml}
            `;
            chatWindow.scrollTo({ top: chatWindow.scrollHeight, behavior: 'smooth' });
        }
    </script>

    <style>
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        .animate-fadeIn { animation: fadeIn 0.3s ease-out forwards; }
    </style>
</body>
</html>