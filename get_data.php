<?php
// get_data.php - API Endpoint untuk WasteRoute
// Menggunakan schema database Anda: fasilitas & laporan_tps

// 1. KONFIGURASI DATABASE
define('DB_HOST', 'localhost');
define('DB_PORT', '5432');
define('DB_NAME', 'wasteroute');
define('DB_USER', 'postgres');
define('DB_PASS', '123456');

// 2. HEADERS untuk JSON API & CORS
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 3. FUNGSI RESPONSE HELPER
function sendResponse($status, $data, $code = 200) {
    http_response_code($code);
    echo json_encode([
        'status' => $status,
        'timestamp' => date('c'),
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// 4. KONEKSI DATABASE
try {
    $dsn = sprintf(
        "pgsql:host=%s;port=%s;dbname=%s;options='--client_encoding=UTF8'",
        DB_HOST, DB_PORT, DB_NAME
    );
    
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

} catch (PDOException $e) {
    sendResponse('error', [
        'message' => 'Koneksi database gagal',
        'debug' => getenv('APP_DEBUG') ? $e->getMessage() : null
    ], 500);
}

// 5. ROUTING ENDPOINT
$action = $_GET['action'] ?? $_POST['action'] ?? 'fasilitas';

switch ($action) {
    
    // ===== GET ALL FASILITAS =====
    case 'fasilitas':
        try {
            $filters = [];
            $where = [];
            $params = [];
            
            // Filter by jenis (TPS/Bank Sampah/Depo)
            if (!empty($_GET['jenis'])) {
                $where[] = "jenis = :jenis";
                $params[':jenis'] = $_GET['jenis'];
            }
            
            // Filter by kecamatan
            if (!empty($_GET['kecamatan'])) {
                $where[] = "kecamatan ILIKE :kecamatan";
                $params[':kecamatan'] = '%' . $_GET['kecamatan'] . '%';
            }
            
            // Filter by status
            if (!empty($_GET['status'])) {
                $where[] = "status = :status";
                $params[':status'] = $_GET['status'];
            }
            
            // Search by nama/alamat
            if (!empty($_GET['q'])) {
                $q = '%' . $_GET['q'] . '%';
                $where[] = "(nama ILIKE :q OR alamat ILIKE :q)";
                $params[':q'] = $q;
            }
            
            $sql = "SELECT id, nama, jenis, kecamatan, alamat, latitude, longitude, layanan_keterangan, status 
                    FROM fasilitas";
            
            if (!empty($where)) {
                $sql .= " WHERE " . implode(' AND ', $where);
            }
            
            $sql .= " ORDER BY nama ASC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $fasilitas = $stmt->fetchAll();
            
            // Transform ke format yang kompatibel dengan JS DATA array
            // Mapping: latitude->lat, longitude->lng, kecamatan->kec, layanan_keterangan->lay
            $data = array_map(function($f) {
                return [
                    'id' => (int)$f['id'],
                    'nama' => $f['nama'],
                    'jenis' => $f['jenis'],
                    'kec' => $f['kecamatan'],  // Map: kecamatan -> kec
                    'alamat' => $f['alamat'],
                    'lat' => (float)$f['latitude'],   // Map: latitude -> lat
                    'lng' => (float)$f['longitude'],  // Map: longitude -> lng
                    'lay' => $f['layanan_keterangan'], // Map: layanan_keterangan -> lay
                    'status' => $f['status']
                ];
            }, $fasilitas);
            
            sendResponse('success', [
                'count' => count($data),
                'fasilitas' => $data
            ]);
            
        } catch (PDOException $e) {
            sendResponse('error', ['message' => 'Gagal mengambil data fasilitas'], 500);
        }
        break;
    
    // ===== GET SINGLE FASILITAS =====
    case 'fasilitas_detail':
        $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        if (!$id) {
            sendResponse('error', ['message' => 'ID fasilitas diperlukan'], 400);
        }
        
        try {
            $stmt = $pdo->prepare("SELECT * FROM fasilitas WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $f = $stmt->fetch();
            
            if (!$f) {
                sendResponse('error', ['message' => 'Fasilitas tidak ditemukan'], 404);
            }
            
            sendResponse('success', [
                'fasilitas' => [
                    'id' => (int)$f['id'],
                    'nama' => $f['nama'],
                    'jenis' => $f['jenis'],
                    'kec' => $f['kecamatan'],
                    'alamat' => $f['alamat'],
                    'lat' => (float)$f['latitude'],
                    'lng' => (float)$f['longitude'],
                    'lay' => $f['layanan_keterangan'],
                    'status' => $f['status']
                ]
            ]);
            
        } catch (PDOException $e) {
            sendResponse('error', ['message' => 'Gagal mengambil data'], 500);
        }
        break;
    
    // ===== SUBMIT LAPORAN TPS PENUH =====
    case 'lapor':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            sendResponse('error', ['message' => 'Method tidak diizinkan'], 405);
        }
        
        $fasilitas_id = filter_input(INPUT_POST, 'fasilitas_id', FILTER_VALIDATE_INT);
        $tingkat = filter_input(INPUT_POST, 'tingkat', FILTER_VALIDATE_INT);
        $catatan = trim($_POST['catatan'] ?? '');
        
        if (!$fasilitas_id || !$tingkat) {
            sendResponse('error', ['message' => 'Data tidak lengkap'], 400);
        }
        
        try {
            // Mulai transaction
            $pdo->beginTransaction();
            
            // 1. Update status fasilitas berdasarkan tingkat kepenuhan
            $status = $tingkat >= 100 ? 'full' : ($tingkat >= 75 ? 'warning' : 'normal');
            
            $stmt = $pdo->prepare("
                UPDATE fasilitas 
                SET status = :status, 
                    updated_at = NOW() 
                WHERE id = :id AND jenis = 'TPS'
            ");
            $stmt->execute([
                ':status' => $status,
                ':id' => $fasilitas_id
            ]);
            
            // 2. Insert ke tabel laporan_tps
            $logStmt = $pdo->prepare("
                INSERT INTO laporan_tps (fasilitas_id, tingkat_kepenuhan, catatan, dilaporkan_pada) 
                VALUES (:fasilitas_id, :tingkat, :catatan, NOW())
            ");
            $logStmt->execute([
                ':fasilitas_id' => $fasilitas_id,
                ':tingkat' => $tingkat,
                ':catatan' => $catatan
            ]);
            
            $pdo->commit();
            
            sendResponse('success', [
                'message' => 'Laporan berhasil dikirim',
                'new_status' => $status,
                'laporan_id' => $pdo->lastInsertId('laporan_tps_id_seq')
            ]);
            
        } catch (PDOException $e) {
            $pdo->rollBack();
            sendResponse('error', ['message' => 'Gagal memproses laporan: ' . $e->getMessage()], 500);
        }
        break;
    
    // ===== GET STATS =====
    case 'stats':
        try {
            $stats = [
                'total' => $pdo->query("SELECT COUNT(*) FROM fasilitas")->fetchColumn(),
                'by_jenis' => $pdo->query("
                    SELECT jenis, COUNT(*) as count 
                    FROM fasilitas 
                    GROUP BY jenis
                ")->fetchAll(),
                'by_status' => $pdo->query("
                    SELECT status, COUNT(*) as count 
                    FROM fasilitas 
                    GROUP BY status
                ")->fetchAll(),
                'by_kecamatan' => $pdo->query("
                    SELECT kecamatan, COUNT(*) as count 
                    FROM fasilitas 
                    GROUP BY kecamatan 
                    ORDER BY count DESC 
                    LIMIT 10
                ")->fetchAll(),
                'total_laporan' => $pdo->query("SELECT COUNT(*) FROM laporan_tps")->fetchColumn()
            ];
            
            sendResponse('success', ['stats' => $stats]);
            
        } catch (PDOException $e) {
            sendResponse('error', ['message' => 'Gagal mengambil statistik'], 500);
        }
        break;
    
    // ===== DEFAULT: TEST CONNECTION =====
    default:
        sendResponse('success', [
            'message' => 'API WasteRoute berjalan',
            'available_actions' => ['fasilitas', 'fasilitas_detail', 'lapor', 'stats'],
            'server_time' => date('c'),
            'database' => DB_NAME
        ]);
}
?>