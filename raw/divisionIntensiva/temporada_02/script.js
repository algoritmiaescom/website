
/* ==========================================================================
   LISTAS FIJAS - editar manualmente aquí los participantes y los contests
   ========================================================================== */
// Timestamps Unix en segundos (UTC), fijos a partir del 12/11/2026 23:05 (CDMX).
const HANDLE_JOIN_TIMESTAMPS = {
  "Marckess": 1794373500,
  "IvanBorquez": 1794373500,
  "Leonardo_Toral": 1794373500,
  "TonyRusher": 1794373500,
  "vokal": 1794373500,
  "Kittyk_son": 1794373500,
  "AlexisNovo8": 1794373500,
  "Remgagagali727": 1794373500,
  "misael5456": 1794373500,
  "JoseRamos": 1794373500,
  "dot_ach": 1794373500,
  "TheBatwave": 1794373500,
  "coyol": 1794373500,
  "rechargoyo": 1794373500,
  "JorgeBM": 1794373500,
  "Grunblinglint": 1794373500,
  "my_aline_09": 1794373500,
  "Covart": 1794373500,
  "ailwdhy": 1794373500,
  "Lua_kagu": 1794373500,
  "hirokikiii": 1794373500,
  "Amaya1": 1794373500,
  "Cez_PP": 1794528300,
  "Marv2248": 1794539100,
  "sebascert": 1794548540,
  "Frank_007": 1794548540,
  "imanolgzz": 1794548540,
  "Yaotl": 1794888000,
  "rodrigo37": 1794888000,
  "KarEGG": 1795119978,
  "08amsf": 1795119978
};

const HANDLES = Object.keys(HANDLE_JOIN_TIMESTAMPS);

/**
 * Lista de contests.
 * Puede contener:
 *  - Número (Contest Simple): ej. 2240
 *  - Arreglo de 2 números (Contest Doble): [idDiv2, idDiv1]
 *    donde:
 *      - Posición 0: ID para usuarios con maxRating < 1900
 *      - Posición 1: ID para usuarios con maxRating >= 1900
 */
const CONTESTS = [
  2290,
  2285,
  [2288,2287],
  2289,
  2292,
  2293
];

/* ==========================================================================
   CONFIG
   ========================================================================== */
const DAYS_MARGIN = 7; // días de margen para hacer el virtual
// Horas adicionales sobre el margen general, por ID de contest.
// Ejemplo: 2272 dispone de 7 días + 24 horas después de finalizar.
const CONTEST_EXTENSION_HOURS = {
  2272: 24
};
const SECONDS_PER_HOUR = 60 * 60;
const API_BASE = "https://codeforces.com/api";

// Constante fija para restar en el cálculo del score ranked total
const FIXED_NEGATIVE = 0;

// Umbral de maxRating para determinar qué contest le corresponde en contests dobles
const RATING_THRESHOLD_DOUBLE = 1900;

const VALID_PARTICIPANT_TYPES = new Set([
  "CONTESTANT",
  "OUT_OF_COMPETITION",
  "VIRTUAL"
]);

// Tipos de participación que suman 1 al Score Ranked:
const RANKED_PARTICIPANT_TYPES = new Set([
  "CONTESTANT",
  "OUT_OF_COMPETITION"
]);

/* ==========================================================================
   ESTADO GLOBAL
   ========================================================================== */
let contestInfo = {};     // contestId -> {name, startTimeSeconds, durationSeconds}
let participation = {};   // handle -> { contestId: { done: true, isRanked: boolean } }
let userRatings = {};     // handle -> { rating: number|null, maxRating: number|null }

/* ==========================================================================
   UTILIDADES Y HELPERS DE CONTESTS
   ========================================================================== */
// Obtiene una lista plana con todos los IDs de contests configurados (para llamadas API)
function getAllContestIds() {
  const ids = new Set();
  CONTESTS.forEach((c) => {
    if (Array.isArray(c)) {
      c.forEach((id) => ids.add(id));
    } else {
      ids.add(c);
    }
  });
  return Array.from(ids);
}

// Determina qué contestId le corresponde a un usuario en base a un elemento de CONTESTS
function getUserTargetContestId(handle, contestItem) {
  if (!Array.isArray(contestItem)) {
    return contestItem; // Contest Simple
  }

  // Contest Doble
  const userInfo = userRatings[handle];
  const maxRating = userInfo ? userInfo.maxRating ?? 0 : 0;

  if (maxRating >= RATING_THRESHOLD_DOUBLE) {
    return contestItem[1]; // Div 1 / Superior
  }
  return contestItem[0]; // Div 2 / Inferior
}

async function fetchJson(url) {
  const res = await fetch(url);
  const data = await res.json();
  if (data.status !== "OK") {
    throw new Error(data.comment || "Error en la API de Codeforces");
  }
  return data.result;
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/* ==========================================================================
   CARGA DE DATOS
   ========================================================================== */
async function loadContestInfo() {
  const list = await fetchJson(`${API_BASE}/contest.list`);
  const allIds = getAllContestIds();
  const wanted = new Set(allIds);
  
  list.forEach((c) => {
    if (wanted.has(c.id)) {
      contestInfo[c.id] = {
        name: c.name,
        startTimeSeconds: c.startTimeSeconds,
        durationSeconds: c.durationSeconds
      };
    }
  });
}

async function loadUserRatings() {
  const handlesParam = HANDLES.join(";");
  try {
    const infos = await fetchJson(
      `${API_BASE}/user.info?handles=${encodeURIComponent(handlesParam)}`
    );
    infos.forEach((u) => {
      userRatings[u.handle] = {
        rating: typeof u.rating === "number" ? u.rating : null,
        maxRating: typeof u.maxRating === "number" ? u.maxRating : null
      };
    });
  } catch (e) {
    HANDLES.forEach((h) => (userRatings[h] = { rating: null, maxRating: null }));
  }
}

function getContestMarginSeconds(contestId) {
  const extraHours = CONTEST_EXTENSION_HOURS[contestId] ?? 0;
  return (DAYS_MARGIN * 24 + extraHours) * SECONDS_PER_HOUR;
}

function isSubmissionWithinWindow(submission, info, contestId) {
  if (!info || info.startTimeSeconds == null || info.durationSeconds == null) return false;
  
  const contestEnd = info.startTimeSeconds + info.durationSeconds;
  const windowEnd = contestEnd + getContestMarginSeconds(contestId);
  const subTime = submission.creationTimeSeconds;
  
  if (subTime == null) return false;
  
  // Permite envíos desde el inicio hasta el fin más el margen configurado.
  return subTime >= info.startTimeSeconds && subTime <= windowEnd;
}

async function loadParticipationForHandle(handle) {
  const userContests = {};
  const allIds = getAllContestIds();
  try {
    const submissions = await fetchJson(
      `${API_BASE}/user.status?handle=${encodeURIComponent(handle)}&from=1&count=10000`
    );
    submissions.forEach((s) => {
      if (!s.author || !allIds.includes(s.contestId)) return;

      const pt = s.author.participantType;
      if (!VALID_PARTICIPANT_TYPES.has(pt)) return;

      const info = contestInfo[s.contestId];
      if (!isSubmissionWithinWindow(s, info, s.contestId)) return;

      const isRanked = RANKED_PARTICIPANT_TYPES.has(pt);

      if (!userContests[s.contestId] || isRanked) {
        userContests[s.contestId] = { done: true, isRanked };
      }
    });
  } catch (e) {
    console.warn(`No se pudo obtener el status de ${handle}:`, e.message);
  }
  participation[handle] = userContests;
}

async function loadAllParticipation() {
  for (const handle of HANDLES) {
    await loadParticipationForHandle(handle);
    await sleep(350);
  }
}

/* ==========================================================================
   LÓGICA DE NEGOCIO
   ========================================================================== */
function getContestState(contestId) {
  const info = contestInfo[contestId];
  const now = Date.now() / 1000;
  if (!info || info.startTimeSeconds == null) {
    return "unknown";
  }
  const end = info.startTimeSeconds + info.durationSeconds;
  if (now < info.startTimeSeconds) return "green"; // todavía no empieza
  if (now <= end + getContestMarginSeconds(contestId)) return "pink"; // en curso o a tiempo de virtual
  return "blue"; // caducado
}

function getCellValue(handle, contestItem) {
  const contestId = getUserTargetContestId(handle, contestItem);
  const info = contestInfo[contestId];
  const joinedAt = HANDLE_JOIN_TIMESTAMPS[handle];

  // El plazo incluye la duración del concurso y sus márgenes adicionales.
  const startTime = info?.startTimeSeconds;
  const expires = startTime != null && info.durationSeconds != null
    ? startTime + info.durationSeconds + getContestMarginSeconds(contestId)
    : null;

  // Quienes ingresaron después de la caducidad no ganan ni pierden puntos.
  if (expires != null && joinedAt != null && joinedAt > expires) {
    return { score: 0, rankedScore: 0, beforeJoin: true };
  }

  const userPart = participation[handle] && participation[handle][contestId];

  // Ingresar durante el plazo permite sumar puntos, pero no recibir penalizaciones.
  if (userPart && userPart.done) {
    return {
      score: 1,
      rankedScore: userPart.isRanked ? 1 : 0
    };
  }

  const state = getContestState(contestId);
  const joinedDuringWindow = startTime != null && joinedAt != null && joinedAt > startTime;
  if (state === "blue" && !joinedDuringWindow) {
    return { score: -4, rankedScore: 0 };
  }

  return { score: 0, rankedScore: 0 };
}

function computeScores(handle) {
  const totals = CONTESTS.reduce(
    (acc, contestItem) => {
      const cell = getCellValue(handle, contestItem);
      acc.score += cell.score;
      acc.rankedScore += cell.rankedScore;
      return acc;
    },
    { score: 0, rankedScore: 0 }
  );

  totals.rankedScore = totals.rankedScore - FIXED_NEGATIVE;
  return totals;
}

function getRatingBucket(rating) {
  if (rating == null) {
    return { label: "unrated", css: "var(--rt-newbie)" };
  }
  if (rating >= 3000) return { label: "legendary grandmaster", css: "var(--rt-lgm)" };
  if (rating >= 2600) return { label: "international grandmaster", css: "var(--rt-igm)" };
  if (rating >= 2400) return { label: "grandmaster", css: "var(--rt-gm)" };
  if (rating >= 2300) return { label: "international master", css: "var(--rt-im)" };
  if (rating >= 2100) return { label: "master", css: "var(--rt-master)" };
  if (rating >= 1900) return { label: "candidate master", css: "var(--rt-cm)" };
  if (rating >= 1600) return { label: "expert", css: "var(--rt-expert)" };
  if (rating >= 1400) return { label: "specialist", css: "var(--rt-specialist)" };
  if (rating >= 1200) return { label: "pupil", css: "var(--rt-pupil)" };
  return { label: "newbie", css: "var(--rt-newbie)" };
}

function computeRanking(rows) {
  let lastScore = null;
  let lastRankedScore = null;
  let lastPos = -1;

  rows.forEach((row, idx) => {
    if (row.score !== lastScore || row.rankedScore !== lastRankedScore) {
      lastPos = idx;
      lastScore = row.score;
      lastRankedScore = row.rankedScore;
    }
    row.position = lastPos;
  });
}

/* ==========================================================================
   COLUMNAS FIJAS AL DESPLAZARSE HORIZONTALMENTE
   ========================================================================== */
function enableStickyColumns() {
  const thead = document.getElementById("table-head");
  const table = thead?.closest("table");
  if (!table) return;

  if (!document.getElementById("sticky-score-columns-style")) {
    const style = document.createElement("style");
    style.id = "sticky-score-columns-style";
    style.textContent = `
      #table-body td.cell-before-join {
        background-color: #d1d5db !important;
        color: #374151 !important;
      }
      #table-body td.cell-zero-expired {
        background-color: #ffffff !important;
      }
      #table-head th:nth-child(-n+3),
      #table-body td:nth-child(-n+3) {
        position: sticky;
        background-color: var(--sticky-score-bg);
        z-index: 2;
      }
      #table-head th:nth-child(-n+3) { z-index: 4; }
      #table-head th:nth-child(1), #table-body td:nth-child(1) { left: 0; }
      #table-head th:nth-child(2), #table-body td:nth-child(2) { left: var(--sticky-left-2); }
      #table-head th:nth-child(3), #table-body td:nth-child(3) { left: var(--sticky-left-3); }
      #table-head th:nth-child(3), #table-body td:nth-child(3) {
        box-shadow: 2px 0 4px -2px rgba(0, 0, 0, 0.25);
      }
    `;
    document.head.appendChild(style);
  }

  // Utiliza el fondo real del contenedor para evitar celdas transparentes.
  let element = table;
  let background = "";
  while (element && !background) {
    const color = getComputedStyle(element).backgroundColor;
    if (color && color !== "transparent" && !/^rgba\([^)]*,\s*0\s*\)$/.test(color)) {
      background = color;
    }
    element = element.parentElement;
  }
  table.style.setProperty("--sticky-score-bg", background || "white");

  const headers = Array.from(thead.querySelectorAll("th")).slice(0, 3);
  if (headers.length !== 3) return;
  const updateOffsets = () => {
    let left = 0;
    headers.forEach((header, index) => {
      if (index > 0) table.style.setProperty(`--sticky-left-${index + 1}`, `${left}px`);
      left += header.getBoundingClientRect().width;
    });
  };
  updateOffsets();
  if (typeof ResizeObserver !== "undefined") {
    const observer = new ResizeObserver(updateOffsets);
    headers.forEach((header) => observer.observe(header));
  } else {
    window.addEventListener("resize", updateOffsets);
  }
}

/* ==========================================================================
   RENDER
   ========================================================================== */
function formatContestDateTime(ts) {
  if (ts == null) return "Fecha no disponible";
  const d = new Date(ts * 1000);
  const day = d.toLocaleDateString("es-MX", {
    day: "numeric", month: "short", year: "numeric"
  });
  const time = d.toLocaleTimeString("es-MX", {
    hour: "2-digit", minute: "2-digit", hour12: false
  });
  return `${day} a las ${time}`;
}

function getContestDeadlineLabel(contestId) {
  const info = contestInfo[contestId];
  if (!info || info.startTimeSeconds == null || info.durationSeconds == null) {
    return "Fecha no disponible";
  }
  const now = Date.now() / 1000;
  if (now < info.startTimeSeconds) {
    return `Empieza el ${formatContestDateTime(info.startTimeSeconds)}`;
  }
  const expires = info.startTimeSeconds + info.durationSeconds + getContestMarginSeconds(contestId);
  return `${now > expires ? "Caducó" : "Caduca"} el ${formatContestDateTime(expires)}`;
}

function createContestLink(cid) {
  const info = contestInfo[cid];
  const name = document.createElement("a");
  name.className = "contest-name";
  name.href = `https://codeforces.com/contest/${cid}`;
  name.target = "_blank";
  name.rel = "noopener noreferrer";
  name.textContent = info ? info.name : `Contest ${cid}`;
  name.title = info ? info.name : `Contest ${cid}`;
  name.style.color = "inherit";
  name.style.textDecoration = "underline";
  name.style.textDecorationColor = "currentColor";
  name.style.textUnderlineOffset = "2px";
  return name;
}

function renderHead() {
  const thead = document.getElementById("table-head");
  const tr = document.createElement("tr");

  const thPos = document.createElement("th");
  thPos.className = "col-pos";
  thPos.textContent = "#";
  tr.appendChild(thPos);

  const thHandle = document.createElement("th");
  thHandle.className = "col-handle";
  thHandle.textContent = "Usuario";
  tr.appendChild(thHandle);

  const thScore = document.createElement("th");
  thScore.className = "col-score";
  thScore.textContent = "Score";
  tr.appendChild(thScore);

  const thRankedScore = document.createElement("th");
  thRankedScore.className = "col-score col-ranked-score";
  thRankedScore.textContent = "Ranked";
  tr.appendChild(thRankedScore);

  CONTESTS.forEach((c) => {
    const th = document.createElement("th");
    th.className = "th-contest";

    if (!Array.isArray(c)) {
      // --- CONTEST SIMPLE ---
      const cid = c;
      const info = contestInfo[cid];
      const state = getContestState(cid);
      const dotClass =
        state === "blue" ? "dot-blue" : state === "pink" ? "dot-pink" : "dot-green";

      const dot = document.createElement("span");
      dot.className = `status-dot ${dotClass}`;

      const nameLink = createContestLink(cid);

      const idSpan = document.createElement("span");
      idSpan.className = "contest-id";
      idSpan.textContent = getContestDeadlineLabel(cid);

      th.appendChild(dot);
      th.appendChild(nameLink);
      th.appendChild(idSpan);
    } else {
      // --- CONTEST DOBLE ---
      const [idDiv2, idDiv1] = c;
      const stateDiv2 = getContestState(idDiv2);
      const stateDiv1 = getContestState(idDiv1);

      // Prioridad de estado visual: blue (expirado) > pink (en rango virtual) > green (futuro/activo)
      let state = "green";
      if (stateDiv2 === "blue" || stateDiv1 === "blue") state = "blue";
      else if (stateDiv2 === "pink" || stateDiv1 === "pink") state = "pink";

      const dotClass =
        state === "blue" ? "dot-blue" : state === "pink" ? "dot-pink" : "dot-green";

      const dot = document.createElement("span");
      dot.className = `status-dot ${dotClass}`;

      const titleContainer = document.createElement("div");
      titleContainer.className = "contest-name-double";

      const link1 = createContestLink(idDiv2);
      const link2 = createContestLink(idDiv1);

      titleContainer.appendChild(link1);
      titleContainer.appendChild(document.createTextNode(" / "));
      titleContainer.appendChild(link2);

      const labelDiv2 = getContestDeadlineLabel(idDiv2);
      const labelDiv1 = getContestDeadlineLabel(idDiv1);

      const idSpan = document.createElement("span");
      idSpan.className = "contest-id";
      idSpan.textContent = labelDiv2 === labelDiv1
        ? labelDiv2
        : `Div. 2: ${labelDiv2} / Div. 1: ${labelDiv1}`;

      th.appendChild(dot);
      th.appendChild(titleContainer);
      th.appendChild(idSpan);
    }

    tr.appendChild(th);
  });

  thead.innerHTML = "";
  thead.appendChild(tr);
}

function renderBody(rows) {
  const tbody = document.getElementById("table-body");
  tbody.innerHTML = "";

  rows.forEach((row) => {
    const tr = document.createElement("tr");

    // Posición
    const tdPos = document.createElement("td");
    tdPos.className = "col-pos";
    const posSpan = document.createElement("span");
    posSpan.className = "pos-cell " + posClass(row.position);
    posSpan.textContent = row.position;
    tdPos.appendChild(posSpan);
    tr.appendChild(tdPos);

    // Handle
    const tdHandle = document.createElement("td");
    tdHandle.className = "col-handle";
    const bucket = getRatingBucket(row.rating);
    const handleLink = document.createElement("a");
    handleLink.className = "handle-cell";
    handleLink.href = `https://codeforces.com/profile/${encodeURIComponent(row.handle)}`;
    handleLink.target = "_blank";
    handleLink.rel = "noopener noreferrer";
    handleLink.style.color = bucket.css;
    handleLink.style.textDecoration = "none";
    handleLink.textContent = row.handle;
    handleLink.title = `${bucket.label}${row.rating != null ? " (" + row.rating + ")" : ""}`;
    tdHandle.appendChild(handleLink);
    tr.appendChild(tdHandle);

    // Score Normal
    const tdScore = document.createElement("td");
    tdScore.className = "col-score";
    const scoreSpan = document.createElement("span");
    scoreSpan.className = "score-cell " + (row.score < 0 ? "score-negative" : "score-normal");
    scoreSpan.textContent = row.score;
    tdScore.appendChild(scoreSpan);
    tr.appendChild(tdScore);

    // Score Ranked
    const tdRankedScore = document.createElement("td");
    tdRankedScore.className = "col-score col-ranked-score";
    const rankedSpan = document.createElement("span");
    rankedSpan.className = "score-cell " + (row.rankedScore < 0 ? "score-negative" : "score-normal");
    rankedSpan.textContent = row.rankedScore;
    tdRankedScore.appendChild(rankedSpan);
    tr.appendChild(tdRankedScore);

    // Celdas de Contests
    CONTESTS.forEach((contestItem) => {
      const td = document.createElement("td");
      const cell = getCellValue(row.handle, contestItem);
      
      td.classList.add(cell.beforeJoin ? "cell-before-join" : cell.score === 1 ? "cell-plus" : cell.score === -4 ? "cell-minus" : "cell-zero");
      if (cell.score === 0 && getContestState(getUserTargetContestId(row.handle, contestItem)) === "blue") {
        td.classList.add("cell-zero-expired");
      }
      if (cell.beforeJoin) {
        td.title = `Contest anterior al ingreso (${new Date(HANDLE_JOIN_TIMESTAMPS[row.handle] * 1000).toLocaleString("es-MX")})`;
      }
      
      const scoreText = cell.score > 0 ? `+${cell.score}` : `${cell.score}`;
      
      td.innerHTML = `${scoreText} <small style="opacity: 0.75; font-size: 0.8em;">(+${cell.rankedScore})</small>`;
      tr.appendChild(td);
    });

    tbody.appendChild(tr);
  });
}

function posClass(position) {
  if (position === 0) return "pos-gold";
  if (position === 1) return "pos-silver";
  if (position === 2) return "pos-bronze";
  return "pos-neutral";
}

/* ==========================================================================
   INIT
   ========================================================================== */
async function init() {
  const statusEl = document.getElementById("status");
  try {
    statusEl.textContent = "Cargando ratings de los usuarios…";
    await loadUserRatings();

    statusEl.textContent = "Cargando información de los contests…";
    await loadContestInfo();

    statusEl.textContent = "Revisando participación de cada usuario en cada contest…";
    await loadAllParticipation();

    const rows = HANDLES.map((handle) => {
      const scores = computeScores(handle);
      return {
        handle,
        rating: userRatings[handle]?.rating ?? null,
        score: scores.score,
        rankedScore: scores.rankedScore
      };
    });

    rows.sort((a, b) => b.score - a.score || b.rankedScore - a.rankedScore);
    computeRanking(rows);

    renderHead();
    renderBody(rows);
    enableStickyColumns();

    statusEl.textContent = `Listo. ${HANDLES.length} usuarios · ${CONTESTS.length} contests.`;
  } catch (err) {
    console.error(err);
    statusEl.textContent =
      "Ocurrió un error al consultar la API de Codeforces: " + err.message;
    statusEl.classList.add("error");
  }
}

document.addEventListener("DOMContentLoaded", init);