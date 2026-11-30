// app.js
import { AppConfig } from "./config.js";

const state = {
  teams: [],
  articles: [],
  machines: [],
  cadences: [],
  stopTypes: [],
  orders: [],
  selectedArticle: null,
  selectedMachine: null,
  selectedCadence: 0,
  selectedOrder: null
};

function headers(prefer = "return=representation") {
  return {
    "Content-Type": "application/json",
    "apikey": AppConfig.key,
    "Authorization": `Bearer ${AppConfig.key}`,
    "Prefer": prefer
  };
}

async function sbGet(path) {
  if (!AppConfig.isConfigured()) {
    throw new Error("يرجى ضبط إعدادات الاتصال (Project URL و Publishable Key) أولاً.");
  }
  const res = await fetch(`${AppConfig.url}/rest/v1/${path}`, {
    method: "GET",
    headers: headers()
  });
  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`خطأ في القراءة (${res.status}): ${errText}`);
  }
  return res.json();
}

async function sbPost(table, payload) {
  if (!AppConfig.isConfigured()) {
    throw new Error("يرجى ضبط إعدادات الاتصال أولاً.");
  }
  const res = await fetch(`${AppConfig.url}/rest/v1/${table}`, {
    method: "POST",
    headers: headers(),
    body: JSON.stringify(payload)
  });
  if (!res.ok) {
    const errText = await res.text();
    throw new Error(`خطأ في الحفظ في ${table} (${res.status}): ${errText}`);
  }
  return res.json();
}

async function ensureOperator(operatorRef) {
  const cleanRef = (operatorRef || "").trim() || "OP-001";
  const existing = await sbGet(`operators?employee_ref=eq.${encodeURIComponent(cleanRef)}&select=id,employee_ref,operator_name`);
  if (existing.length > 0) return existing[0].id;

  const created = await sbPost("operators", {
    operator_name: `Opérateur ${cleanRef}`,
    employee_ref: cleanRef,
    active: 1
  });
  return created[0].id;
}

export async function loadInitialData() {
  const [teams, articles, machines, cadences, stopTypes, orders] = await Promise.all([
    sbGet("teams?select=*&order=id.asc"),
    sbGet("articles?select=*&order=article_ref.asc"),
    sbGet("machines?select=*&order=machine_ref.asc"),
    sbGet("cadence_import?select=*"),
    sbGet("stop_types?select=*&order=id.asc"),
    sbGet("production_orders?select=*&order=id.desc")
  ]);

  state.teams = teams;
  state.articles = articles;
  state.machines = machines;
  state.cadences = cadences;
  state.stopTypes = stopTypes;
  state.orders = orders;

  renderSelects();
}

function renderSelects() {
  const teamSelect = document.getElementById("teamSelect");
  const articleSelect = document.getElementById("articleSelect");
  const stopSelect = document.getElementById("stopTypeSelect");

  teamSelect.innerHTML = state.teams.map(t =>
    `<option value="${t.id}">${t.team_name} (${t.start_time.slice(0, 5)} - ${t.end_time.slice(0, 5)})</option>`
  ).join("");

  articleSelect.innerHTML = `<option value="">-- اختر مرجع القطعة --</option>` + state.articles.map(a =>
    `<option value="${a.id}">${a.article_ref}${a.description ? " - " + a.description : ""}</option>`
  ).join("");

  stopSelect.innerHTML = `<option value="">لا يوجد توقف</option>` + state.stopTypes.map(s =>
    `<option value="${s.id}" data-excluded="${s.excluded_from_planned_time}">${s.stop_name}</option>`
  ).join("");
}

function updateOrderUI(preferredOrderId = null) {
  const articleId = state.selectedArticle ? Number(state.selectedArticle.id) : 0;
  const orderAlert = document.getElementById("orderAlert");

// في دالة updateOrderUI داخل app.js:
  state.selectedOrder = (preferredOrderId
    ? state.orders.find(o => Number(o.id) === Number(preferredOrderId) && o.status === "open")
    : null
  ) || state.orders.find(
    o => Number(o.article_id) === articleId && o.status === "open"
  ) || null;


  
 /* state.selectedOrder = (preferredOrderId
    ? state.orders.find(o => Number(o.id) === Number(preferredOrderId))
    : null
  ) || state.orders.find(
    o => Number(o.article_id) === articleId && o.status !== "completed" && o.status !== "closed"
  ) || null;*/

  if (!articleId) {
    document.getElementById("orderDisplay").value = "";
    orderAlert.classList.add("d-none");
    return;
  }

  if (!state.selectedOrder) {
    document.getElementById("orderDisplay").value = "لا يوجد أمر تصنيع نشط (OF)";
    orderAlert.className = "alert alert-danger mt-2 mb-0 d-flex justify-content-between align-items-center flex-wrap gap-2";
    orderAlert.innerHTML = `
      <span>لا يوجد أمر تصنيع (OF) مسجل لهذه القطعة. يجب إنشاؤه وتحديد عدد القطع المطلوب بلوغها.</span>
      <button type="button" id="openOrderModalBtn" class="btn btn-sm btn-danger">إنشاء أمر تصنيع (OF)</button>
    `;
    orderAlert.classList.remove("d-none");
    document.getElementById("openOrderModalBtn").addEventListener("click", openCreateOrderModal);
  } else {
    const unitWeight = Number(state.selectedArticle?.raw_weight_g || 0);
    const targetQty = Number(state.selectedOrder.target_quantity || 0);
    const totalWeightKg = (targetQty * unitWeight) / 1000;
    document.getElementById("orderDisplay").value =
      `${state.selectedOrder.order_ref} | الهدف: ${targetQty} قطعة (${totalWeightKg.toFixed(2)} kg)`;
    orderAlert.classList.add("d-none");
  }
}

export function openCreateOrderModal() {
  if (!state.selectedArticle) {
    alert("يرجى اختيار القطعة أولاً.");
    return;
  }
  const stamp = new Date().toISOString().slice(2, 10).replace(/-/g, "");
  document.getElementById("modalArticleLabel").value =
    `${state.selectedArticle.article_ref}${state.selectedArticle.description ? " - " + state.selectedArticle.description : ""}`;
  document.getElementById("orderRefInput").value = `OF-${state.selectedArticle.article_ref}-${stamp}`;
  document.getElementById("targetQtyInput").value = "";
  document.getElementById("orderNotesInput").value = "";

  const modal = new bootstrap.Modal(document.getElementById("createOrderModal"));
  modal.show();
}

export async function createProductionOrder(event) {
  event.preventDefault();
  try {
    if (!state.selectedArticle) {
      throw new Error("لم يتم تحديد القطعة.");
    }

    const orderRef = document.getElementById("orderRefInput").value.trim();
    const targetQty = Number(document.getElementById("targetQtyInput").value);
    const notes = document.getElementById("orderNotesInput").value.trim() || null;

    if (!orderRef) {
      throw new Error("يرجى إدخال مرجع أمر التصنيع (OF).");
    }
    if (!targetQty || targetQty <= 0) {
      throw new Error("يرجى إدخال عدد القطع التي يجب بلوغها (أكبر من 0).");
    }

    const created = await sbPost("production_orders", {
      order_ref: orderRef,
      article_id: Number(state.selectedArticle.id),
      target_quantity: targetQty,
      status: "open",
      started_at: new Date().toISOString().slice(0, 19),
      notes
    });

    const newOrder = created[0];
    state.orders = await sbGet("production_orders?select=*&order=id.desc");
    updateOrderUI(newOrder.id);

    bootstrap.Modal.getInstance(document.getElementById("createOrderModal")).hide();
    alert(`تم إنشاء أمر التصنيع (${newOrder.order_ref}) بهدف ${newOrder.target_quantity} قطعة.`);
  } catch (err) {
    alert(err.message);
  }
}

export function onArticleChange() {
  const articleId = Number(document.getElementById("articleSelect").value);
  state.selectedArticle = state.articles.find(a => Number(a.id) === articleId) || null;

  const cadenceRow = state.cadences.find(c => Number(c.article_id) === articleId) || null;
  state.selectedMachine = cadenceRow
    ? state.machines.find(m => Number(m.id) === Number(cadenceRow.machine_id)) || null
    : null;
  state.selectedCadence = cadenceRow ? Number(cadenceRow.cadence_value) : 0;

  document.getElementById("machineDisplay").value = state.selectedMachine
    ? `${state.selectedMachine.machine_ref}${state.selectedMachine.machine_name ? " - " + state.selectedMachine.machine_name : ""}`
    : "غير محددة";

  document.getElementById("cadenceDisplay").value = state.selectedCadence
    ? `${state.selectedCadence} pieces/hour`
    : "غير متوفرة";

  updateOrderUI();

  if (state.selectedArticle && !state.selectedOrder) {
    openCreateOrderModal();
  }

  recalculatePreview();
}

export function recalculatePreview() {
  const hours = Math.max(0, Number(document.getElementById("hoursInput").value) || 0);
  const stopMinutes = Math.max(0, Number(document.getElementById("stopMinutesInput").value) || 0);
  const goodQty = Math.max(0, Number(document.getElementById("goodQtyInput").value) || 0);
  const rejQty = Math.max(0, Number(document.getElementById("rejQtyInput").value) || 0);
  const totalQty = goodQty + rejQty;

  const stopOpt = document.getElementById("stopTypeSelect").selectedOptions[0];
  const isExcluded = stopOpt ? Number(stopOpt.dataset.excluded || 0) === 1 : false;

  const plannedMinutes = hours * 60;
  const effectiveMinutes = isExcluded ? plannedMinutes : Math.max(0, plannedMinutes - stopMinutes);
  const theoreticalQty = (effectiveMinutes / 60) * state.selectedCadence;
  const trsPercent = theoreticalQty > 0 ? Math.min(999, (totalQty / theoreticalQty) * 100) : 0;

  const unitWeightG = Number(state.selectedArticle?.raw_weight_g || 0);
  const consumedWeightG = totalQty * unitWeightG;

  document.getElementById("trsPreview").textContent = `${trsPercent.toFixed(1)}%`;
  document.getElementById("weightPreview").textContent = `${consumedWeightG.toFixed(2)} g (${(consumedWeightG / 1000).toFixed(3)} kg)`;
}

export async function saveShiftSession(event) {
  event.preventDefault();
  try {
    if (!state.selectedArticle || !state.selectedMachine) {
      throw new Error("تأكد من اختيار القطعة وتوفر الآلة.");
    }
    if (!state.selectedOrder) {
      openCreateOrderModal();
      throw new Error("يجب إنشاء أمر تصنيع (OF) وتحديد عدد القطع المطلوبة قبل حفظ الوردية.");
    }

    const operatorId = await ensureOperator(document.getElementById("operatorRefInput").value);
    const teamId = Number(document.getElementById("teamSelect").value);
    const startDate = document.getElementById("sessionDateInput").value;
    const hours = Math.max(0.1, Number(document.getElementById("hoursInput").value) || 8);
    const goodQty = Math.max(0, Number(document.getElementById("goodQtyInput").value) || 0);
    const rejQty = Math.max(0, Number(document.getElementById("rejQtyInput").value) || 0);
    const totalQty = goodQty + rejQty;
    const stopTypeId = Number(document.getElementById("stopTypeSelect").value) || null;
    const stopMinutes = Math.max(0, Number(document.getElementById("stopMinutesInput").value) || 0);
    const notes = document.getElementById("notesInput").value.trim() || null;

    const startIso = `${startDate}T06:00:00`;
    const endDateObj = new Date(new Date(startIso).getTime() + hours * 3600 * 1000);
    const endIso = endDateObj.toISOString().slice(0, 19);

    const sessions = await sbPost("work_sessions", {
      machine_id: state.selectedMachine.id,
      order_id: state.selectedOrder.id,
      team_id: teamId,
      operator_id: operatorId,
      started_at: startIso,
      ended_at: endIso,
      status: "completed",
      notes
    });
    const sessionId = sessions[0].id;

    await sbPost("production_records", {
      session_id: sessionId,
      produced_quantity: totalQty,
      good_quantity: goodQty,
      rejected_quantity: rejQty,
      recorded_at: new Date().toISOString().slice(0, 19),
      notes
    });

    const unitWeightG = Number(state.selectedArticle.raw_weight_g || 0);
    const unitLengthMm = Number(state.selectedArticle.piece_length_mm || 0);
    await sbPost("material_consumption", {
      session_id: sessionId,
      actual_weight_g: Number((totalQty * unitWeightG).toFixed(3)),
      actual_length_mm: Number((totalQty * unitLengthMm).toFixed(3)),
      recorded_at: new Date().toISOString().slice(0, 19),
      notes
    });

    if (stopTypeId && stopMinutes > 0) {
      await sbPost("machine_stops", {
        session_id: sessionId,
        stop_type_id: stopTypeId,
        started_at: startIso,
        ended_at: endIso,
        duration_minutes: stopMinutes,
        notes
      });
    }

    alert("تم حفظ الوردية بنجاح في Supabase!");
    await loadInitialData();
  } catch (err) {
    alert(err.message);
  }
}

export async function loadDailyReport() {
  const day = document.getElementById("dailyDateInput").value;
  if (!day) return;

  const sessions = await sbGet(
    `work_sessions?started_at=gte.${day}T00:00:00&started_at=lte.${day}T23:59:59&select=id,started_at,ended_at,machine_id,order_id,team_id,operator_id`
  );
  const records = await sbGet("production_records?select=session_id,produced_quantity");
  const stops = await sbGet("machine_stops?select=session_id,duration_minutes");

  const qtyBySession = {};
  records.forEach(r => {
    qtyBySession[r.session_id] = (qtyBySession[r.session_id] || 0) + Number(r.produced_quantity || 0);
  });

  const stopBySession = {};
  stops.forEach(s => {
    stopBySession[s.session_id] = (stopBySession[s.session_id] || 0) + Number(s.duration_minutes || 0);
  });

  const tbody = document.getElementById("dailyTableBody");
  tbody.innerHTML = sessions.map(s => {
    const team = state.teams.find(t => Number(t.id) === Number(s.team_id));
    const machine = state.machines.find(m => Number(m.id) === Number(s.machine_id));
    const order = state.orders.find(o => Number(o.id) === Number(s.order_id));
    const article = order ? state.articles.find(a => Number(a.id) === Number(order.article_id)) : null;
    const cadence = article ? state.cadences.find(c => Number(c.article_id) === Number(article.id)) : null;

    const mins = Math.max(1, (new Date(s.ended_at) - new Date(s.started_at)) / 60000);
    const effMins = Math.max(0, mins - (stopBySession[s.id] || 0));
    const theo = cadence ? (effMins / 60) * Number(cadence.cadence_value || 0) : 0;
    const prod = qtyBySession[s.id] || 0;
    const trs = theo > 0 ? ((prod / theo) * 100).toFixed(1) + "%" : "-";

    return `
      <tr>
        <td>${team ? team.team_name : s.team_id}</td>
        <td>${machine ? machine.machine_ref : s.machine_id}</td>
        <td>${article ? article.article_ref : "-"}</td>
        <td>${order ? order.order_ref : "-"}</td>
        <td>${prod}</td>
        <td>${(stopBySession[s.id] || 0).toFixed(0)} min</td>
        <td>${trs}</td>
      </tr>
    `;
  }).join("") || `<tr><td colspan="7" class="text-center text-muted">لا توجد ورديات مسجلة في هذا اليوم.</td></tr>`;
}

export async function loadMonthlyReport() {
  const month = document.getElementById("monthInput").value;
  if (!month) return;

  const start = `${month}-01T00:00:00`;
  const [y, m] = month.split("-").map(Number);
  const lastDay = new Date(y, m, 0).getDate();
  const end = `${month}-${String(lastDay).padStart(2, "0")}T23:59:59`;

  const sessions = await sbGet(
    `work_sessions?started_at=gte.${start}&started_at=lte.${end}&select=id,started_at,ended_at,machine_id,order_id`
  );
  const records = await sbGet("production_records?select=session_id,produced_quantity");
  const consumptions = await sbGet("material_consumption?select=session_id,actual_weight_g");

  const qtyMap = {};
  records.forEach(r => qtyMap[r.session_id] = (qtyMap[r.session_id] || 0) + Number(r.produced_quantity || 0));

  const weightMap = {};
  consumptions.forEach(c => weightMap[c.session_id] = (weightMap[c.session_id] || 0) + Number(c.actual_weight_g || 0));

  const grouped = {};
  sessions.forEach(s => {
    const order = state.orders.find(o => Number(o.id) === Number(s.order_id));
    const article = order ? state.articles.find(a => Number(a.id) === Number(order.article_id)) : null;
    const machine = state.machines.find(m => Number(m.id) === Number(s.machine_id));
    const cadence = article ? state.cadences.find(c => Number(c.article_id) === Number(article.id)) : null;

    const key = `${article?.article_ref || "N/A"}__${order?.order_ref || "N/A"}__${machine?.machine_ref || "N/A"}`;
    if (!grouped[key]) {
      grouped[key] = {
        articleRef: article?.article_ref || "-",
        orderRef: order?.order_ref || "-",
        machineRef: machine?.machine_ref || "-",
        qty: 0,
        weightG: 0,
        theoQty: 0
      };
    }

    const hours = Math.max(0, (new Date(s.ended_at) - new Date(s.started_at)) / 3600000);
    grouped[key].qty += qtyMap[s.id] || 0;
    grouped[key].weightG += weightMap[s.id] || 0;
    grouped[key].theoQty += cadence ? hours * Number(cadence.cadence_value || 0) : 0;
  });

  const tbody = document.getElementById("monthlyTableBody");
  tbody.innerHTML = Object.values(grouped).map(row => {
    const trs = row.theoQty > 0 ? ((row.qty / row.theoQty) * 100).toFixed(1) + "%" : "-";
    return `
      <tr>
        <td>${row.articleRef}</td>
        <td>${row.orderRef}</td>
        <td>${row.machineRef}</td>
        <td>${row.qty}</td>
        <td>${(row.weightG / 1000).toFixed(3)} kg</td>
        <td>${trs}</td>
      </tr>
    `;
  }).join("") || `<tr><td colspan="6" class="text-center text-muted">لا توجد بيانات لهذا الشهر.</td></tr>`;
    }
                                                                              
