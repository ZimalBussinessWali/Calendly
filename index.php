<?php
/**
 * ScheduleFlow - Complete Calendly Clone
 * Features: Calendar Booking, Dashboard, Availability Settings, SQLite Database
 */

// 1. Start Session & Error Reporting
session_start();
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// 2. Database Configuration
define('DB_FILE', __DIR__ . '/scheduleflow_db.sqlite');

// 3. Database Connection with Error Handling
function getDB() {
    static $db = null;
    if ($db !== null) return $db;

    try {
        // Check if directory is writable
        if (!is_writable(__DIR__)) {
            throw new Exception("Server Error: The directory is not writable. Please set permissions to 755 or 777.");
        }

        $db = new PDO('sqlite:' . DB_FILE);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Create Tables
        $db->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT UNIQUE NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE IF NOT EXISTS availability (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                day_of_week INTEGER NOT NULL,
                start_time TEXT NOT NULL,
                end_time TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS meetings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                guest_name TEXT NOT NULL,
                guest_email TEXT NOT NULL,
                meeting_date TEXT NOT NULL,
                start_time TEXT NOT NULL,
                end_time TEXT NOT NULL,
                notes TEXT,
                status TEXT DEFAULT 'scheduled',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );
        ");
        
        return $db;
    } catch (Exception $e) {
        die("<div style='padding:20px; background:#fee; color:#c00; font-family:sans-serif;'>
                <h3>Database Connection Failed</h3>
                <p>" . $e->getMessage() . "</p>
                <p>Please ensure this folder has write permissions.</p>
             </div>");
    }
}

// 4. Handle AJAX POST Requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $db = getDB();
    $response = ['success' => false, 'message' => 'Unknown error'];

    try {
        switch ($_POST['action']) {
            // Save Availability Settings
            case 'save_availability':
                if (!isset($_SESSION['user_id'])) throw new Exception("Not logged in");
                
                $userId = $_SESSION['user_id'];
                $data = json_decode($_POST['json_data'], true);
                
                // Clear old availability
                $db->prepare("DELETE FROM availability WHERE user_id = ?")->execute([$userId]);
                
                // Insert new availability
                $stmt = $db->prepare("INSERT INTO availability (user_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)");
                foreach ($data as $day => $times) {
                    if (!empty($times['start']) && !empty($times['end'])) {
                        $stmt->execute([$userId, $day, $times['start'], $times['end']]);
                    }
                }
                $response = ['success' => true, 'message' => 'Availability updated!'];
                break;

            // Book a Meeting
            case 'book_meeting':
                $required = ['user_id', 'guest_name', 'guest_email', 'meeting_date', 'start_time'];
                foreach($required as $field) {
                    if(empty($_POST[$field])) throw new Exception("Missing field: $field");
                }

                // Calculate end time (30 min slot)
                $start = $_POST['start_time'];
                $end = date('H:i', strtotime('+30 minutes', strtotime($start)));

                $stmt = $db->prepare("INSERT INTO meetings (user_id, guest_name, guest_email, meeting_date, start_time, end_time, notes, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'scheduled')");
                $stmt->execute([
                    $_POST['user_id'],
                    $_POST['guest_name'],
                    $_POST['guest_email'],
                    $_POST['meeting_date'],
                    $start,
                    $end,
                    $_POST['notes'] ?? ''
                ]);
                $response = ['success' => true, 'message' => 'Meeting booked!'];
                break;

            // Get Availability for Calendar
            case 'get_availability':
                $userId = $_POST['user_id'] ?? 1;
                $stmt = $db->prepare("SELECT * FROM availability WHERE user_id = ?");
                $stmt->execute([$userId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $formatted = [];
                foreach($rows as $row) {
                    $formatted[$row['day_of_week']] = [
                        'start' => $row['start_time'],
                        'end' => $row['end_time']
                    ];
                }
                $response = ['success' => true, 'availability' => $formatted];
                break;

            // Get Booked Slots for specific date
            case 'get_booked_slots':
                $userId = $_POST['user_id'] ?? 1;
                $date = $_POST['date'];
                $stmt = $db->prepare("SELECT start_time FROM meetings WHERE user_id = ? AND meeting_date = ? AND status != 'cancelled'");
                $stmt->execute([$userId, $date]);
                $slots = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
                $response = ['success' => true, 'booked' => $slots];
                break;

            // Dashboard: Get Meetings
            case 'get_meetings':
                if (!isset($_SESSION['user_id'])) {
                    // Auto-create user if session lost but cookie exists logic would go here
                    // For now, return empty
                    $response = ['success' => true, 'meetings' => []];
                    break;
                }
                $userId = $_SESSION['user_id'];
                $stmt = $db->prepare("SELECT * FROM meetings WHERE user_id = ? ORDER BY meeting_date DESC, start_time ASC");
                $stmt->execute([$userId]);
                $meetings = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $response = ['success' => true, 'meetings' => $meetings];
                break;

            // Cancel Meeting
            case 'cancel_meeting':
                $id = $_POST['id'];
                $stmt = $db->prepare("UPDATE meetings SET status = 'cancelled' WHERE id = ?");
                $stmt->execute([$id]);
                $response = ['success' => true];
                break;
        }
    } catch (Exception $e) {
        $response = ['success' => false, 'message' => $e->getMessage()];
    }
    
    echo json_encode($response);
    exit;
}

// 5. Handle Page Logic (Login/Logout/Init)
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: ?");
    exit;
}

// Auto-initialize user for demo if not set
if (!isset($_SESSION['user_id'])) {
    $db = getDB();
    // Check if demo user exists
    $stmt = $db->query("SELECT * FROM users WHERE email = 'demo@user.com' LIMIT 1");
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        // Create demo user
        $db->exec("INSERT INTO users (name, email) VALUES ('Demo User', 'demo@user.com')");
        $userId = $db->lastInsertId();
        
        // Create default availability (Mon-Fri 9-5)
        $stmt = $db->prepare("INSERT INTO availability (user_id, day_of_week, start_time, end_time) VALUES (?, ?, ?, ?)");
        for($i=1; $i<=5; $i++) {
            $stmt->execute([$userId, $i, '09:00', '17:00']);
        }
        $user = ['id' => $userId, 'name' => 'Demo User'];
    }
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['name'];
}

 $page = $_GET['page'] ?? 'home';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ScheduleFlow - Scheduling Platform</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #f3f4f6; }
        .btn { transition: all 0.2s; }
        .btn:hover { transform: translateY(-1px); }
        .modal-overlay { background: rgba(0,0,0,0.5); backdrop-filter: blur(4px); }
        .calendar-day { transition: all 0.15s; }
        .calendar-day:hover:not(.disabled) { background: #e5e7eb; transform: scale(1.05); }
        .calendar-day.selected { background: #4f46e5; color: white; font-weight: bold; }
        .time-slot:hover:not(.booked) { border-color: #4f46e5; background: #eef2ff; }
        .time-slot.selected { background: #4f46e5; color: white; }
        .time-slot.booked { opacity: 0.4; text-decoration: line-through; cursor: not-allowed; }
    </style>
</head>
<body class="min-h-screen">

    <!-- Navigation -->
    <nav class="bg-white shadow-sm sticky top-0 z-40">
        <div class="max-w-6xl mx-auto px-4 py-3 flex justify-between items-center">
            <a href="?" class="text-xl font-bold text-indigo-600 flex items-center gap-2">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                ScheduleFlow
            </a>
            <div class="flex gap-4 items-center">
                <a href="?page=booking" class="text-gray-600 hover:text-indigo-600">Book</a>
                <a href="?page=dashboard" class="text-gray-600 hover:text-indigo-600">Dashboard</a>
                <?php if(isset($_SESSION['user_name'])): ?>
                <span class="text-sm bg-gray-100 px-3 py-1 rounded-full"><?= htmlspecialchars($_SESSION['user_name']) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <!-- Main Content -->
    <main class="max-w-6xl mx-auto p-4">

        <!-- HOME PAGE -->
        <?php if($page === 'home'): ?>
        <div class="text-center py-20">
            <h1 class="text-5xl font-bold text-gray-800 mb-4">Schedule Meetings Effortlessly</h1>
            <p class="text-xl text-gray-500 mb-8">Set your availability and let others book time with you.</p>
            <div class="flex gap-4 justify-center">
                <a href="?page=booking" class="bg-indigo-600 text-white px-8 py-3 rounded-lg font-semibold shadow hover:bg-indigo-700">Book a Meeting</a>
                <a href="?page=dashboard" class="bg-white text-gray-700 px-8 py-3 rounded-lg font-semibold shadow border hover:bg-gray-50">Go to Dashboard</a>
            </div>
        </div>

        <!-- DASHBOARD PAGE -->
        <?php elseif($page === 'dashboard'): ?>
        
        <div class="grid md:grid-cols-3 gap-6 mt-8">
            <!-- Sidebar -->
            <div class="bg-white p-6 rounded-xl shadow h-fit">
                <h3 class="font-bold text-lg mb-4">Quick Actions</h3>
                <button onclick="openModal()" class="w-full bg-indigo-50 text-indigo-700 py-2 rounded-lg font-medium hover:bg-indigo-100 mb-3">
                    Set Availability
                </button>
                <div class="border-t pt-4 mt-4">
                    <h4 class="font-semibold text-sm text-gray-500 mb-2">Stats</h4>
                    <div class="flex justify-between text-sm mb-2">
                        <span>Upcoming</span>
                        <span id="statUpcoming" class="font-bold text-green-600">0</span>
                    </div>
                    <div class="flex justify-between text-sm mb-2">
                        <span>Cancelled</span>
                        <span id="statCancelled" class="font-bold text-red-600">0</span>
                    </div>
                </div>
            </div>

            <!-- Meetings List -->
            <div class="md:col-span-2 bg-white p-6 rounded-xl shadow">
                <h3 class="font-bold text-lg mb-4">Scheduled Meetings</h3>
                <div id="meetingsList">
                    <p class="text-gray-400 text-center py-8">Loading meetings...</p>
                </div>
            </div>
        </div>

        <!-- Availability Modal -->
        <div id="availModal" class="fixed inset-0 modal-overlay hidden z-50 flex items-center justify-center">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-lg p-6 relative">
                <button onclick="closeModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600">&times;</button>
                <h3 class="text-xl font-bold mb-4">Set Weekly Availability</h3>
                <form id="availForm" class="space-y-3">
                    <div class="grid grid-cols-3 gap-2 font-medium text-sm text-gray-500 pb-2 border-b">
                        <div>Day</div>
                        <div>Start</div>
                        <div>End</div>
                    </div>
                    <?php 
                    $days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
                    foreach($days as $i => $day): 
                    ?>
                    <div class="grid grid-cols-3 gap-2 items-center">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" class="day-check" data-day="<?= $i ?>" checked>
                            <span><?= $day ?></span>
                        </label>
                        <input type="time" class="start-time border rounded p-2" data-day="<?= $i ?>" value="09:00">
                        <input type="time" class="end-time border rounded p-2" data-day="<?= $i ?>" value="17:00">
                    </div>
                    <?php endforeach; ?>
                    <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded-lg font-semibold mt-4 hover:bg-indigo-700">
                        Save Availability
                    </button>
                </form>
            </div>
        </div>

        <!-- BOOKING PAGE -->
        <?php elseif($page === 'booking'): ?>
        
        <div class="grid md:grid-cols-2 gap-8 mt-8">
            <!-- Calendar -->
            <div class="bg-white p-6 rounded-xl shadow">
                <div class="flex justify-between items-center mb-4">
                    <button id="prevMonth" class="p-2 hover:bg-gray-100 rounded">&larr;</button>
                    <h3 id="currentMonth" class="text-xl font-bold"></h3>
                    <button id="nextMonth" class="p-2 hover:bg-gray-100 rounded">&rarr;</button>
                </div>
                <div class="grid grid-cols-7 gap-1 text-center text-xs font-medium text-gray-500 mb-2">
                    <div>Sun</div><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div>
                </div>
                <div id="calendarDays" class="grid grid-cols-7 gap-1"></div>
            </div>

            <!-- Time Slots & Form -->
            <div class="bg-white p-6 rounded-xl shadow">
                <h3 class="text-lg font-bold mb-4" id="dateDisplay">Select a Date</h3>
                
                <!-- Time Slots -->
                <div id="timeSlots" class="grid grid-cols-3 gap-2 mb-6">
                    <p class="col-span-3 text-gray-400 text-center py-8">Select a date to see available times.</p>
                </div>

                <!-- Booking Form (Hidden initially) -->
                <div id="bookingFormContainer" class="hidden border-t pt-4 mt-4">
                    <h4 class="font-bold mb-3">Your Details</h4>
                    <form id="bookingForm" class="space-y-3">
                        <input type="hidden" id="inputDate" name="meeting_date">
                        <input type="hidden" id="inputTime" name="start_time">
                        <input type="hidden" name="action" value="book_meeting">
                        <input type="hidden" name="user_id" value="<?= $_SESSION['user_id'] ?? 1 ?>">
                        
                        <input type="text" name="guest_name" placeholder="Your Name" required class="w-full border rounded p-2">
                        <input type="email" name="guest_email" placeholder="Email Address" required class="w-full border rounded p-2">
                        <textarea name="notes" placeholder="Notes (optional)" class="w-full border rounded p-2"></textarea>
                        
                        <button type="submit" class="w-full bg-indigo-600 text-white py-2 rounded font-semibold hover:bg-indigo-700">
                            Confirm Booking
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

    </main>

    <script>
        // ========== LOGIC FOR DASHBOARD ==========
        const Dashboard = {
            init: () => {
                Dashboard.loadMeetings();
                Dashboard.loadAvailabilityToForm();
                document.getElementById('availForm').addEventListener('submit', Dashboard.saveAvailability);
            },
            
            loadMeetings: async () => {
                const fd = new FormData();
                fd.append('action', 'get_meetings');
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                
                const list = document.getElementById('meetingsList');
                const container = document.getElementById('meetingsList');
                
                if(!res.meetings || res.meetings.length === 0) {
                    container.innerHTML = '<p class="text-gray-400 text-center py-8">No meetings scheduled yet.</p>';
                    return;
                }

                // Update stats
                let up = 0, canc = 0;
                let html = '';
                
                res.meetings.forEach(m => {
                    const isPast = new Date(m.meeting_date) < new Date();
                    const isCancelled = m.status === 'cancelled';
                    if(isCancelled) canc++;
                    if(!isPast && !isCancelled) up++;

                    const statusBadge = isCancelled 
                        ? '<span class="text-xs bg-red-100 text-red-600 px-2 py-1 rounded">Cancelled</span>'
                        : (isPast ? '<span class="text-xs bg-gray-100 text-gray-600 px-2 py-1 rounded">Past</span>'
                                 : '<span class="text-xs bg-green-100 text-green-600 px-2 py-1 rounded">Upcoming</span>');

                    html += `
                        <div class="border rounded-lg p-4 mb-2 flex justify-between items-center ${isCancelled ? 'opacity-50' : ''}">
                            <div>
                                <div class="flex items-center gap-2 mb-1">
                                    <h4 class="font-semibold">${m.guest_name}</h4>
                                    ${statusBadge}
                                </div>
                                <p class="text-sm text-gray-500">${m.meeting_date} at ${m.start_time}</p>
                                <p class="text-xs text-gray-400">${m.guest_email}</p>
                            </div>
                            ${!isCancelled && !isPast ? `<button onclick="Dashboard.cancelMeeting(${m.id})" class="text-xs text-red-500 hover:underline">Cancel</button>` : ''}
                        </div>
                    `;
                });
                
                container.innerHTML = html;
                document.getElementById('statUpcoming').innerText = up;
                document.getElementById('statCancelled').innerText = canc;
            },

            loadAvailabilityToForm: async () => {
                const fd = new FormData();
                fd.append('action', 'get_availability');
                fd.append('user_id', '<?= $_SESSION['user_id'] ?? 1 ?>');
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                
                if(res.availability) {
                    for(let day in res.availability) {
                        const data = res.availability[day];
                        const checkbox = document.querySelector(`.day-check[data-day="${day}"]`);
                        const start = document.querySelector(`.start-time[data-day="${day}"]`);
                        const end = document.querySelector(`.end-time[data-day="${day}"]`);
                        
                        if(checkbox) {
                            checkbox.checked = true;
                            start.value = data.start;
                            end.value = data.end;
                        }
                    }
                }
            },

            saveAvailability: async (e) => {
                e.preventDefault();
                const data = {};
                document.querySelectorAll('.day-check').forEach(el => {
                    if(el.checked) {
                        const day = el.dataset.day;
                        data[day] = {
                            start: document.querySelector(`.start-time[data-day="${day}"]`).value,
                            end: document.querySelector(`.end-time[data-day="${day}"]`).value
                        };
                    }
                });

                const fd = new FormData();
                fd.append('action', 'save_availability');
                fd.append('json_data', JSON.stringify(data));
                
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                if(res.success) {
                    alert('Availability Saved!');
                    closeModal();
                } else {
                    alert('Error: ' + res.message);
                }
            },

            cancelMeeting: async (id) => {
                if(!confirm('Cancel this meeting?')) return;
                const fd = new FormData();
                fd.append('action', 'cancel_meeting');
                fd.append('id', id);
                await fetch('', { method: 'POST', body: fd });
                Dashboard.loadMeetings();
            }
        };

        // ========== LOGIC FOR BOOKING ==========
        const Booking = {
            currentDate: new Date(),
            availability: {},
            bookedSlots: [],
            
            init: async () => {
                await Booking.loadAvailability();
                Booking.renderCalendar();
                
                document.getElementById('prevMonth').addEventListener('click', () => {
                    Booking.currentDate.setMonth(Booking.currentDate.getMonth() - 1);
                    Booking.renderCalendar();
                });
                document.getElementById('nextMonth').addEventListener('click', () => {
                    Booking.currentDate.setMonth(Booking.currentDate.getMonth() + 1);
                    Booking.renderCalendar();
                });
                
                document.getElementById('bookingForm').addEventListener('submit', Booking.submitBooking);
            },

            loadAvailability: async () => {
                const fd = new FormData();
                fd.append('action', 'get_availability');
                fd.append('user_id', '<?= $_SESSION['user_id'] ?? 1 ?>');
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                if(res.success) Booking.availability = res.availability;
            },

            renderCalendar: () => {
                const year = Booking.currentDate.getFullYear();
                const month = Booking.currentDate.getMonth();
                const today = new Date();
                today.setHours(0,0,0,0);
                
                const months = ["January","February","March","April","May","June","July","August","September","October","November","December"];
                document.getElementById('currentMonth').innerText = months[month] + " " + year;
                
                const grid = document.getElementById('calendarDays');
                grid.innerHTML = '';
                
                // First day of month
                const firstDay = new Date(year, month, 1).getDay();
                const daysInMonth = new Date(year, month+1, 0).getDate();
                
                // Empty slots
                for(let i=0; i<firstDay; i++) grid.appendChild(document.createElement('div'));
                
                // Days
                for(let day=1; day<=daysInMonth; day++) {
                    const date = new Date(year, month, day);
                    const dateStr = date.toISOString().split('T')[0];
                    const dayOfWeek = date.getDay();
                    
                    const div = document.createElement('div');
                    div.className = 'calendar-day p-2 text-center rounded cursor-pointer relative';
                    div.innerText = day;
                    
                    if(date < today) {
                        div.classList.add('disabled', 'text-gray-300');
                    } else {
                        // Check availability
                        if(Booking.availability[dayOfWeek]) {
                            div.classList.add('bg-green-50');
                            div.innerHTML += `<span class="absolute bottom-1 left-1/2 transform -translate-x-1/2 w-1 h-1 bg-green-500 rounded-full"></span>`;
                        }
                        
                        div.addEventListener('click', () => Booking.selectDate(dateStr, dayOfWeek));
                    }
                    
                    grid.appendChild(div);
                }
            },

            selectDate: async (dateStr, dayOfWeek) => {
                // Highlight selected
                document.querySelectorAll('.calendar-day').forEach(el => el.classList.remove('selected'));
                event.target.classList.add('selected');
                
                document.getElementById('dateDisplay').innerText = new Date(dateStr).toDateString();
                document.getElementById('inputDate').value = dateStr;
                document.getElementById('bookingFormContainer').classList.add('hidden');
                
                // Load booked slots
                const fd = new FormData();
                fd.append('action', 'get_booked_slots');
                fd.append('user_id', '<?= $_SESSION['user_id'] ?? 1 ?>');
                fd.append('date', dateStr);
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                Booking.bookedSlots = res.booked || [];
                
                Booking.renderTimeSlots(dayOfWeek);
            },

            renderTimeSlots: (dayOfWeek) => {
                const container = document.getElementById('timeSlots');
                const avail = Booking.availability[dayOfWeek];
                
                if(!avail) {
                    container.innerHTML = '<p class="col-span-3 text-red-500 text-center py-4">No availability set for this day.</p>';
                    return;
                }

                let slots = [];
                let [sh, sm] = avail.start.split(':').map(Number);
                let [eh, em] = avail.end.split(':').map(Number);
                
                // Generate 30 min slots
                while(sh < eh || (sh === eh && sm < em)) {
                    const time = `${String(sh).padStart(2,'0')}:${String(sm).padStart(2,'0')}`;
                    slots.push(time);
                    
                    sm += 30;
                    if(sm >= 60) { sh++; sm = 0; }
                }
                
                let html = '';
                slots.forEach(time => {
                    const isBooked = Booking.bookedSlots.includes(time);
                    html += `<div class="time-slot border p-2 rounded text-center cursor-pointer ${isBooked ? 'booked' : ''}" 
                                 data-time="${time}">${time} ${isBooked ? '(Booked)' : ''}</div>`;
                });
                
                container.innerHTML = html;
                
                // Add click events
                container.querySelectorAll('.time-slot:not(.booked)').forEach(el => {
                    el.addEventListener('click', (e) => {
                        document.querySelectorAll('.time-slot').forEach(t => t.classList.remove('selected'));
                        e.target.classList.add('selected');
                        
                        document.getElementById('inputTime').value = e.target.dataset.time;
                        document.getElementById('bookingFormContainer').classList.remove('hidden');
                    });
                });
            },

            submitBooking: async (e) => {
                e.preventDefault();
                const fd = new FormData(e.target);
                
                const res = await fetch('', { method: 'POST', body: fd }).then(r => r.json());
                if(res.success) {
                    alert('Meeting booked successfully!');
                    window.location.href = '?page=dashboard';
                } else {
                    alert('Error: ' + res.message);
                }
            }
        };

        // ========== UTILITIES ==========
        function openModal() { document.getElementById('availModal').classList.remove('hidden'); }
        function closeModal() { document.getElementById('availModal').classList.add('hidden'); }

        // Initialize based on page
        document.addEventListener('DOMContentLoaded', () => {
            const page = '<?= $page ?>';
            if(page === 'dashboard') Dashboard.init();
            if(page === 'booking') Booking.init();
        });
    </script>
</body>
</html>
