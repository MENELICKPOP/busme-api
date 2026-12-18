const API = {
  trips: '../api/trips.php',
  bookings: '../api/bookings.php',
  users: '../api/users.php',
  logout: '../auth/logout.php',
};

const TOTAL_BUS_SEATS = 32;

const globalAlert = document.getElementById('globalAlert');
const sessionBadge = document.getElementById('sessionBadge');
const roleSubtitle = document.getElementById('roleSubtitle');
const workspaceContent = document.getElementById('workspaceContent');

let cachedTrips = [];
let cachedBookings = [];
let cachedUsers = [];
let currentUser = null;
let activeTripId = null;
let selectedSeatNumber = '';

function getLoggedInUser() {
  const raw = localStorage.getItem('bus_user');
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw);
    if (!parsed || !parsed.user_id || !parsed.role) return null;
    return parsed;
  } catch (_) {
    return null;
  }
}

currentUser = getLoggedInUser();

if (!currentUser) {
  window.location.replace('login.html');
} else {
  workspaceContent.style.display = 'block';
}

const isAdmin = currentUser && (currentUser.role === 'admin' || currentUser.role === 'agent');
const isPassenger = currentUser && currentUser.role === 'passenger';

function applyRolePermissions() {
  if (!currentUser) return;

  sessionBadge.textContent = `${currentUser.full_name} · ${currentUser.role}`;
  roleSubtitle.textContent = isAdmin ? 'Admin Control' : 'Passenger';

  document.getElementById('usersTabBtn').style.display = isAdmin ? 'inline-block' : 'none';
  document.getElementById('tripFormCard').style.display = isAdmin ? 'block' : 'none';
  document.getElementById('tripsListHeading').textContent = isAdmin ? 'All Trips' : 'Available Trips';
  document.getElementById('bookingsTabBtn').textContent = isAdmin ? 'Booked Trips & Bookings' : 'My Bookings';
  document.getElementById('bookingsHeading').textContent = isAdmin ? 'Booked Trips & Bookings' : 'My Bookings';

  const userGroup = document.getElementById('bookingUserGroup');
  const userSelect = document.getElementById('bookingUserId');
  const nameInput = document.getElementById('passengerName');

  if (isPassenger) {
    userSelect.innerHTML = `<option value="${currentUser.user_id}" selected>${escapeHtml(currentUser.full_name)}</option>`;
    userGroup.style.display = 'none';
    if (!nameInput.value) {
      nameInput.value = currentUser.full_name || '';
    }
  } else {
    userGroup.style.display = 'flex';
  }
}

function showAlert(type, message) {
  if (!globalAlert) return;
  globalAlert.className = `alert show ${type}`;
  globalAlert.textContent = message;
  setTimeout(() => {
    globalAlert.classList.remove('show');
  }, 4500);
}

function escapeHtml(str) {
  return String(str ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');
}

function toDatetimeLocal(mysqlDt) {
  if (!mysqlDt) return '';
  return mysqlDt.replace(' ', 'T').slice(0, 16);
}

function fromDatetimeLocal(dtLocal) {
  if (!dtLocal) return '';
  return dtLocal.replace('T', ' ') + (dtLocal.length === 16 ? ':00' : '');
}

document.querySelectorAll('.tab-btn').forEach((btn) => {
  btn.addEventListener('click', () => {
    if (btn.dataset.tab === 'usersTab' && !isAdmin) return;
    document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
    document.querySelectorAll('.panel').forEach((p) => p.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById(btn.dataset.tab).classList.add('active');
  });
});

document.getElementById('logoutBtn').addEventListener('click', async () => {
  try {
    await fetch(API.logout, { method: 'POST' });
  } catch (_) {}
  localStorage.removeItem('bus_user');
  window.location.replace('login.html');
});

// --- TRIPS ---
async function loadTrips() {
  const res = await fetch(API.trips);
  const json = await res.json();
  cachedTrips = json.data || [];

  const visibleTrips = isPassenger
    ? cachedTrips.filter((t) => t.status === 'scheduled' || t.status === 'boarding')
    : cachedTrips;

  const tbody = document.getElementById('tripsTableBody');

  if (!visibleTrips.length) {
    tbody.innerHTML = '<tr><td colspan="8" class="muted">No trips available right now.</td></tr>';
    return;
  }

  tbody.innerHTML = visibleTrips
    .map((t) => {
      const canBook = (t.status === 'scheduled' || t.status === 'boarding') && Number(t.available_seats) > 0;
      const adminButtons = isAdmin
        ? `
          <button type="button" class="btn-secondary btn-sm" onclick="setTripStatus(${t.trip_id}, 'departed')" ${t.status === 'departed' ? 'disabled' : ''}>Depart</button>
          <button type="button" class="btn-secondary btn-sm" onclick="setTripStatus(${t.trip_id}, 'cancelled')" ${t.status === 'cancelled' ? 'disabled' : ''}>Cancel Trip</button>
          <button type="button" class="btn-secondary btn-sm" onclick="editTrip(${t.trip_id})">Edit</button>
          <button type="button" class="btn-primary btn-sm" onclick="deleteTrip(${t.trip_id})">Delete</button>
        `
        : '';

      const seatButton = `<button type="button" class="btn-primary btn-sm" onclick="openSeatPicker(${t.trip_id})" ${!canBook ? 'disabled' : ''}>Choose Seat</button>`;

      return `
        <tr>
          <td>${t.trip_id}</td>
          <td>${escapeHtml(t.bus_company)}</td>
          <td>${escapeHtml(t.origin_city)} &rarr; ${escapeHtml(t.destination_city)}</td>
          <td>${escapeHtml(t.departure_time)}</td>
          <td>${Number(t.fare).toLocaleString()}</td>
          <td>${t.available_seats} / ${t.total_seats}</td>
          <td><span class="badge ${escapeHtml(t.status)}">${escapeHtml(t.status)}</span></td>
          <td style="display:flex; gap:0.35rem; flex-wrap:wrap;">
            ${seatButton}
            ${adminButtons}
          </td>
        </tr>
      `;
    })
    .join('');

  if (activeTripId) {
    renderBusSeats(activeTripId);
  }
}

window.setTripStatus = async function (tripId, nextStatus) {
  if (!isAdmin) return;
  const trip = cachedTrips.find((t) => Number(t.trip_id) === Number(tripId));
  if (!trip) return;

  const payload = {
    bus_company: trip.bus_company,
    origin_city: trip.origin_city,
    destination_city: trip.destination_city,
    departure_time: trip.departure_time,
    arrival_time: trip.arrival_time,
    fare: trip.fare,
    total_seats: trip.total_seats,
    status: nextStatus,
  };

  const res = await fetch(`${API.trips}?id=${encodeURIComponent(tripId)}`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json();

  if (!res.ok || !data.success) {
    showAlert('error', data.message || 'Could not update trip status.');
    return;
  }

  showAlert('success', `Trip #${tripId} marked as ${nextStatus}.`);
  await Promise.all([loadTrips(), loadBookings()]);
};

window.editTrip = function (id) {
  if (!isAdmin) return;
  const t = cachedTrips.find((x) => Number(x.trip_id) === Number(id));
  if (!t) return;
  document.getElementById('tripId').value = t.trip_id;
  document.getElementById('busCompany').value = t.bus_company;
  document.getElementById('originCity').value = t.origin_city;
  document.getElementById('destinationCity').value = t.destination_city;
  document.getElementById('departureTime').value = toDatetimeLocal(t.departure_time);
  document.getElementById('arrivalTime').value = toDatetimeLocal(t.arrival_time);
  document.getElementById('fare').value = t.fare;
  document.getElementById('totalSeats').value = t.total_seats;
  document.getElementById('tripStatus').value = t.status;
  document.getElementById('tripFormTitle').textContent = `Edit Trip #${t.trip_id}`;
  document.getElementById('tripSubmitBtn').textContent = 'Update Trip';
  document.getElementById('tripCancelEditBtn').style.display = 'inline-block';
};

function resetTripForm() {
  document.getElementById('tripForm').reset();
  document.getElementById('tripId').value = '';
  document.getElementById('totalSeats').value = '32';
  document.getElementById('tripFormTitle').textContent = 'Create Trip';
  document.getElementById('tripSubmitBtn').textContent = 'Save Trip';
  document.getElementById('tripCancelEditBtn').style.display = 'none';
}

document.getElementById('tripCancelEditBtn').addEventListener('click', resetTripForm);

document.getElementById('tripForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!isAdmin) return;

  const id = document.getElementById('tripId').value;
  const payload = {
    bus_company: document.getElementById('busCompany').value.trim(),
    origin_city: document.getElementById('originCity').value.trim(),
    destination_city: document.getElementById('destinationCity').value.trim(),
    departure_time: fromDatetimeLocal(document.getElementById('departureTime').value),
    arrival_time: fromDatetimeLocal(document.getElementById('arrivalTime').value),
    fare: document.getElementById('fare').value,
    total_seats: document.getElementById('totalSeats').value,
    status: document.getElementById('tripStatus').value,
  };

  if (!payload.bus_company || !payload.origin_city || !payload.destination_city) {
    showAlert('error', 'Company, origin, and destination are required.');
    return;
  }

  const url = id ? `${API.trips}?id=${encodeURIComponent(id)}` : API.trips;
  const method = id ? 'PUT' : 'POST';

  const res = await fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json();

  if (!res.ok || !data.success) {
    showAlert('error', (data.errors && data.errors.join(' ')) || data.message || 'Failed to save trip.');
    return;
  }

  showAlert('success', data.message);
  resetTripForm();
  await loadTrips();
});

window.deleteTrip = async function (id) {
  if (!isAdmin) return;
  if (!confirm(`Delete trip #${id}?`)) return;
  const res = await fetch(`${API.trips}?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  const data = await res.json();
  if (!res.ok || !data.success) {
    showAlert('error', data.message || 'Could not delete trip.');
    return;
  }
  if (Number(activeTripId) === Number(id)) {
    closeSeatPicker();
  }
  showAlert('success', data.message);
  await loadTrips();
};

// --- 32-SEAT BUS DIAGRAM ---
function getBookedSeatsForTrip(tripId) {
  const booked = new Set();
  for (const b of cachedBookings) {
    if (Number(b.trip_id) === Number(tripId) && b.status !== 'cancelled') {
      const normalized = String(b.seat_number || '').trim().toUpperCase();
      if (normalized) booked.add(normalized);
      const numeric = Number(normalized);
      if (!Number.isNaN(numeric) && numeric >= 1 && numeric <= TOTAL_BUS_SEATS) {
        booked.add(String(numeric).padStart(2, '0'));
        booked.add(String(numeric));
      }
    }
  }
  return booked;
}

window.openSeatPicker = function (tripId) {
  const trip = cachedTrips.find((t) => Number(t.trip_id) === Number(tripId));
  if (!trip) return;

  activeTripId = Number(trip.trip_id);
  selectedSeatNumber = '';

  document.getElementById('bookingTripId').value = activeTripId;
  document.getElementById('seatNumber').value = '';
  document.getElementById('seatNumberDisplay').value = '';
  document.getElementById('selectedTripHeading').textContent = `${trip.bus_company} — ${trip.origin_city} to ${trip.destination_city}`;
  document.getElementById('selectedTripSummary').textContent = `Departure: ${trip.departure_time} · Fare: ${Number(trip.fare).toLocaleString()} RWF · 32 Seats`;
  document.getElementById('seatPickerCard').style.display = 'block';

  renderBusSeats(activeTripId);
  document.getElementById('seatPickerCard').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
};

function closeSeatPicker() {
  activeTripId = null;
  selectedSeatNumber = '';
  document.getElementById('bookingTripId').value = '';
  document.getElementById('seatNumber').value = '';
  document.getElementById('seatNumberDisplay').value = '';
  document.getElementById('seatPickerCard').style.display = 'none';
}

document.getElementById('closeSeatPickerBtn').addEventListener('click', closeSeatPicker);

function renderBusSeats(tripId) {
  const grid = document.getElementById('busSeatGrid');
  if (!grid) return;

  const bookedSet = getBookedSeatsForTrip(tripId);
  let seatNum = 1;
  const rowsHtml = [];

  for (let r = 0; r < 8; r++) {
    const rowCells = [];
    for (let c = 0; c < 4; c++) {
      if (c === 2) {
        rowCells.push('<span class="bus-aisle">|</span>');
      }
      const code = String(seatNum).padStart(2, '0');
      const isBooked = bookedSet.has(code) || bookedSet.has(String(seatNum));
      const isSelected = selectedSeatNumber === code;

      let cls = 'seat-btn';
      if (isBooked) cls += ' booked';
      else if (isSelected) cls += ' selected';

      rowCells.push(`
        <button
          type="button"
          class="${cls}"
          data-seat="${code}"
          ${isBooked ? 'disabled title="Booked"' : `onclick="selectSeat('${code}')"`}
        >${code}</button>
      `);
      seatNum++;
    }
    rowsHtml.push(`<div class="bus-row">${rowCells.join('')}</div>`);
  }

  grid.innerHTML = rowsHtml.join('');
}

window.selectSeat = function (code) {
  selectedSeatNumber = code;
  document.getElementById('seatNumber').value = code;
  document.getElementById('seatNumberDisplay').value = `Seat ${code}`;
  renderBusSeats(activeTripId);
};

// --- BOOKINGS ---
async function loadBookings() {
  const res = await fetch(API.bookings);
  const json = await res.json();
  cachedBookings = json.data || [];

  const rows = isPassenger && currentUser
    ? cachedBookings.filter((b) => Number(b.user_id) === Number(currentUser.user_id))
    : cachedBookings;

  const tbody = document.getElementById('bookingsTableBody');

  if (!rows.length) {
    tbody.innerHTML = '<tr><td colspan="9" class="muted">No bookings found.</td></tr>';
  } else {
    tbody.innerHTML = rows
      .map(
        (b) => `
        <tr>
          <td>${b.booking_id}</td>
          <td>${escapeHtml(b.passenger_name)}</td>
          <td>${escapeHtml(b.passenger_phone)}</td>
          <td>${escapeHtml(b.origin_city)} &rarr; ${escapeHtml(b.destination_city)}</td>
          <td><span class="badge ${escapeHtml(b.trip_status || '')}">${escapeHtml(b.trip_status || 'scheduled')}</span></td>
          <td>${escapeHtml(b.seat_number)}</td>
          <td>${Number(b.total_amount).toLocaleString()}</td>
          <td><span class="badge ${escapeHtml(b.status)}">${escapeHtml(b.status)}</span></td>
          <td style="display:flex; gap:0.35rem; flex-wrap:wrap;">
            ${b.status !== 'cancelled' ? `<button type="button" class="btn-secondary btn-sm" onclick="cancelBooking(${b.booking_id})">Cancel</button>` : ''}
            ${isAdmin && b.trip_id && b.trip_status !== 'departed' ? `<button type="button" class="btn-secondary btn-sm" onclick="setTripStatus(${b.trip_id}, 'departed')">Depart Trip</button>` : ''}
            ${isAdmin ? `<button type="button" class="btn-primary btn-sm" onclick="deleteBooking(${b.booking_id})">Delete</button>` : ''}
          </td>
        </tr>`
      )
      .join('');
  }

  if (activeTripId) {
    renderBusSeats(activeTripId);
  }
}

document.getElementById('bookingForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const payload = {
    user_id: isPassenger ? currentUser.user_id : document.getElementById('bookingUserId').value,
    trip_id: document.getElementById('bookingTripId').value,
    passenger_name: document.getElementById('passengerName').value.trim(),
    passenger_phone: document.getElementById('passengerPhone').value.trim(),
    seat_number: document.getElementById('seatNumber').value.trim(),
    seats_count: 1,
  };

  if (!payload.trip_id || !payload.seat_number) {
    showAlert('error', 'Please choose a seat on the 32-seat bus first.');
    return;
  }
  if (!payload.user_id || !payload.passenger_name || !payload.passenger_phone) {
    showAlert('error', 'Please fill out passenger name and phone number.');
    return;
  }

  const res = await fetch(API.bookings, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json();

  if (!res.ok || !data.success) {
    showAlert('error', (data.errors && data.errors.join(' ')) || data.message || 'Booking failed.');
    return;
  }

  showAlert('success', `Seat ${payload.seat_number} booked.`);
  selectedSeatNumber = '';
  document.getElementById('seatNumber').value = '';
  document.getElementById('seatNumberDisplay').value = '';
  document.getElementById('passengerPhone').value = '';
  if (!isPassenger) {
    document.getElementById('passengerName').value = '';
  }
  await Promise.all([loadTrips(), loadBookings()]);
});

window.cancelBooking = async function (id) {
  const res = await fetch(`${API.bookings}?id=${encodeURIComponent(id)}`, {
    method: 'PUT',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ status: 'cancelled' }),
  });
  const data = await res.json();
  if (!res.ok || !data.success) {
    showAlert('error', data.message || 'Could not cancel booking.');
    return;
  }
  showAlert('success', 'Booking cancelled and seat released.');
  await Promise.all([loadTrips(), loadBookings()]);
};

window.deleteBooking = async function (id) {
  if (!isAdmin) return;
  if (!confirm(`Delete booking #${id}?`)) return;
  const res = await fetch(`${API.bookings}?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  const data = await res.json();
  if (!res.ok || !data.success) {
    showAlert('error', data.message || 'Could not delete booking.');
    return;
  }
  showAlert('success', data.message);
  await Promise.all([loadTrips(), loadBookings()]);
};

// --- USERS (ADMIN) ---
async function loadUsers() {
  if (!isAdmin) return;

  const res = await fetch(API.users);
  const json = await res.json();
  cachedUsers = json.data || [];

  const tbody = document.getElementById('usersTableBody');
  const userSelect = document.getElementById('bookingUserId');
  userSelect.innerHTML = '<option value="">-- Choose User --</option>';

  if (!cachedUsers.length) {
    tbody.innerHTML = '<tr><td colspan="6" class="muted">No users found.</td></tr>';
    return;
  }

  tbody.innerHTML = cachedUsers
    .map(
      (u) => `
      <tr>
        <td>${u.user_id}</td>
        <td>${escapeHtml(u.full_name)}</td>
        <td>${escapeHtml(u.email)}</td>
        <td><span class="badge ${escapeHtml(u.role)}">${escapeHtml(u.role)}</span></td>
        <td>${Number(u.is_active) === 1 ? 'Active' : 'Inactive'}</td>
        <td style="display:flex; gap:0.35rem;">
          <button type="button" class="btn-secondary btn-sm" onclick="editUser(${u.user_id})">Edit</button>
          <button type="button" class="btn-primary btn-sm" onclick="deleteUser(${u.user_id})">Delete</button>
        </td>
      </tr>`
    )
    .join('');

  userSelect.innerHTML += cachedUsers
    .filter((u) => Number(u.is_active) === 1)
    .map((u) => `<option value="${u.user_id}">${escapeHtml(u.full_name)} (${escapeHtml(u.role)})</option>`)
    .join('');
}

window.editUser = function (id) {
  if (!isAdmin) return;
  const u = cachedUsers.find((x) => Number(x.user_id) === Number(id));
  if (!u) return;
  document.getElementById('userId').value = u.user_id;
  document.getElementById('userFullName').value = u.full_name;
  document.getElementById('userEmail').value = u.email;
  document.getElementById('userPassword').value = '';
  document.getElementById('userRole').value = u.role;
  document.getElementById('userActive').value = String(u.is_active);
  document.getElementById('pwHint').textContent = '(leave blank to keep current)';
  document.getElementById('userFormTitle').textContent = `Edit User #${u.user_id}`;
  document.getElementById('userSubmitBtn').textContent = 'Update User';
  document.getElementById('userCancelEditBtn').style.display = 'inline-block';
};

function resetUserForm() {
  document.getElementById('userForm').reset();
  document.getElementById('userId').value = '';
  document.getElementById('pwHint').textContent = '(min 6 chars)';
  document.getElementById('userFormTitle').textContent = 'Create User';
  document.getElementById('userSubmitBtn').textContent = 'Save User';
  document.getElementById('userCancelEditBtn').style.display = 'none';
}

document.getElementById('userCancelEditBtn').addEventListener('click', resetUserForm);

document.getElementById('userForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!isAdmin) return;

  const id = document.getElementById('userId').value;
  const pw = document.getElementById('userPassword').value;

  const payload = {
    full_name: document.getElementById('userFullName').value.trim(),
    email: document.getElementById('userEmail').value.trim(),
    role: document.getElementById('userRole').value,
    is_active: Number(document.getElementById('userActive').value),
  };

  if (pw) {
    payload.password = pw;
  }

  const url = id ? `${API.users}?id=${encodeURIComponent(id)}` : API.users;
  const method = id ? 'PUT' : 'POST';

  const res = await fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
  const data = await res.json();

  if (!res.ok || !data.success) {
    showAlert('error', (data.errors && data.errors.join(' ')) || data.message || 'User save failed.');
    return;
  }

  showAlert('success', data.message);
  resetUserForm();
  await loadUsers();
});

window.deleteUser = async function (id) {
  if (!isAdmin) return;
  if (!confirm(`Delete user #${id}?`)) return;
  const res = await fetch(`${API.users}?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
  const data = await res.json();
  if (!res.ok || !data.success) {
    showAlert('error', data.message || 'Could not delete user.');
    return;
  }
  showAlert('success', data.message);
  await loadUsers();
};

if (currentUser) {
  applyRolePermissions();
  const tasks = [loadTrips(), loadBookings()];
  if (isAdmin) tasks.push(loadUsers());
  Promise.all(tasks).catch(() => {
    showAlert('error', 'Could not connect to API. Check XAMPP Apache & MySQL.');
  });
}
