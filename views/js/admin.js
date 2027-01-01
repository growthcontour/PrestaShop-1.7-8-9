/**
 * Growth Contour — вкладка "Каталог": запуск обміну, прогрес, очищення розділу.
 */
(function () {
	"use strict";

	function init() {
		var root = document.getElementById("gc-catalog");
		if (!root) return;
		var url = root.getAttribute("data-url");
		var T = JSON.parse(document.getElementById("gc-texts").textContent);
		var errorBox = document.getElementById("gc-run-error");
		var rows = {};
		var timer = null;
		var busyImages = false;
		var wiping = {};
		var notice = {}; // розділ → повідомлення, доки немає нового обміну

		Array.prototype.forEach.call(root.querySelectorAll("#gc-jobs tbody tr"), function (tr) {
			rows[tr.getAttribute("data-entity")] = tr;
		});

		// Після збереження відкривається та сама вкладка
		Array.prototype.forEach.call(document.querySelectorAll('#gc-form a[data-toggle="tab"]'), function (a) {
			a.addEventListener("click", function () {
				document.getElementById("gc-tab").value = a.getAttribute("href").slice(1);
				if (a.getAttribute("href") === "#gc-catalog") refresh();
			});
		});

		function call(action, data) {
			var body = new FormData();
			body.append("gc_ajax", action);
			Object.keys(data || {}).forEach(function (k) {
				body.append(k, data[k]);
			});
			return fetch(url, { method: "POST", body: body, credentials: "same-origin" })
				.then(function (r) {
					return r.json();
				})
				.catch(function () {
					return { error: T.network };
				});
		}

		function showError(text) {
			errorBox.textContent = text || "";
			errorBox.style.display = text ? "" : "none";
		}

		function show(el, on) {
			el.style.display = on ? "" : "none";
		}

		function el(tag, cls, text) {
			var n = document.createElement(tag);
			if (cls) n.className = cls;
			if (text !== undefined) n.textContent = text;
			return n;
		}

		function draw(entity, count, job) {
			var tr = rows[entity];
			tr.querySelector(".gc-count").textContent = count === null || count === undefined ? "—" : count;
			var progress = tr.querySelector(".gc-progress");
			var result = tr.querySelector(".gc-result");
			var active = !!job && !job.stalled && (job.status === "queued" || job.status === "running");
			if (!wiping[entity]) {
				progress.textContent = "";
				result.textContent = "";
				if (!job) {
					progress.appendChild(el("span", "text-muted", notice[entity] || T.never));
				} else {
					var pct = job.total > 0 ? Math.min(100, Math.round((job.done / job.total) * 100)) : job.status === "done" ? 100 : 0;
					var kind = { done: "success", error: "danger", cancelled: "warning" }[job.status] || "info";
					var bar = el("div", "progress");
					bar.style.marginBottom = "4px";
					var fill = el("div", "progress-bar progress-bar-" + kind);
					fill.style.width = pct + "%";
					bar.appendChild(fill);
					progress.appendChild(bar);
					progress.appendChild(el("small", "", (job.stalled ? T.stalled : T[job.status] || job.status) + " · " + job.done + " / " + job.total + (job.updated_at ? " · " + job.updated_at : "")));
					var parts = ["created", "updated", "unchanged", "skipped", "errors", "pruned"]
						.filter(function (k) {
							return job[k] > 0;
						})
						.map(function (k) {
							return T[k] + ": " + job[k];
						});
					result.appendChild(el("div", "", parts.join(", ")));
					if (job.last_error) result.appendChild(el("small", "text-danger", job.last_error));
				}
			}
			show(tr.querySelector(".gc-run"), !active);
			show(tr.querySelector(".gc-cancel"), active);
			show(tr.querySelector(".gc-resume"), !active && !!job && job.resumable);
			return active;
		}

		function refresh() {
			clearTimeout(timer);
			call("stats").then(function (r) {
				var active = false;
				if (r.error) {
					showError(r.error);
				} else {
					Object.keys(rows).forEach(function (e) {
						active = draw(e, r.counts[e], r.jobs[e]) || active;
					});
					document.getElementById("gc-images").textContent = r.images ? T.images + " " + r.images : "";
					if (r.images && !busyImages) {
						// Поки сторінка відкрита — допомагаємо черзі фото
						busyImages = true;
						call("images").then(function (x) {
							busyImages = false;
							if (!x.error && x.left) refresh();
						});
					}
				}
				if (active || (r && r.images)) timer = setTimeout(refresh, 4000);
			});
		}

		function run(entity, resume) {
			showError("");
			call("run", { entity: entity, resume: resume ? 1 : "", force: document.getElementById("gc-force").checked ? 1 : "" }).then(function (r) {
				if (r.error) showError(r.error);
				else document.getElementById("gc-force").checked = false;
				refresh();
			});
		}

		function wipe(entity, after) {
			var out = rows[entity].querySelector(".gc-result");
			wiping[entity] = true;
			call("wipe", { entity: entity, confirm: "DELETE", after: after }).then(function (r) {
				if (r.error) {
					wiping[entity] = false;
					showError(r.error);
					refresh();
				} else if (r.done) {
					wiping[entity] = false;
					notice[entity] = T.wiped;
					refresh();
				} else {
					out.textContent = T.wiping + " " + r.left;
					wipe(entity, r.after);
				}
			});
		}

		Object.keys(rows).forEach(function (e) {
			var tr = rows[e];
			tr.querySelector(".gc-run").addEventListener("click", function () {
				run(e, false);
			});
			tr.querySelector(".gc-resume").addEventListener("click", function () {
				run(e, true);
			});
			tr.querySelector(".gc-cancel").addEventListener("click", function () {
				call("cancel", { entity: e }).then(refresh);
			});
			tr.querySelector(".gc-wipe").addEventListener("click", function () {
				var word = window.prompt(T.wipe);
				if (word === null) return;
				if (word.trim() !== "DELETE") return showError(T.wipe);
				showError("");
				wipe(e, 0);
			});
		});
		document.getElementById("gc-run-all").addEventListener("click", function () {
			run("all", false);
		});
		if (/(^|\s)active(\s|$)/.test(root.className)) refresh();
	}

	if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
	else init();
})();

/**
 * Вкладка "Замовлення": передача всіх замовлень частинами. Стан зберігає сервер, тож сторінку можна закрити.
 */
(function () {
	"use strict";

	function init() {
		var root = document.getElementById("gc-orders-export");
		if (!root) return;
		var url = root.getAttribute("data-url");
		var T = JSON.parse(document.getElementById("gc-texts").textContent);
		var bar = root.querySelector(".progress");
		var text = root.querySelector(".gc-export-text");
		var error = root.querySelector(".gc-export-error");
		var busy = false;
		var state = null;
		var fails = 0;

		function button(name) {
			return root.querySelector('[data-do="' + name + '"]');
		}
		function call(what) {
			var body = new FormData();
			body.append("gc_ajax", "orders");
			body.append("do", what);
			return fetch(url, { method: "POST", body: body, credentials: "same-origin" }).then(function (r) {
				return r.json();
			});
		}
		function draw(s) {
			state = s;
			var sent = Number(s.sent) + Number(s.rejected);
			// Поки передача йшла, з'явилися нові замовлення — більше 100 % не буває
			var total = Math.max(Number(s.total), sent);
			text.textContent = (T["orders_" + s.state] || "").replace("%1$s", s.sent).replace("%2$s", total) + (Number(s.rejected) ? " " + T.orders_rejected + " " + s.rejected : "");
			error.textContent = s.error || "";
			bar.style.display = s.state === "new" ? "none" : "";
			bar.firstChild.style.width = (s.state === "done" ? 100 : total ? Math.floor((sent / total) * 100) : 0) + "%";
			button("start").style.display = s.state === "running" ? "none" : "";
			button("resume").style.display = s.state === "paused" || s.state === "error" ? "" : "none";
			button("stop").style.display = s.state === "running" ? "" : "none";
		}
		function run(what) {
			if (busy) return;
			busy = true;
			call(what)
				.then(function (s) {
					fails = 0;
					if (s.state) draw(s);
					else error.textContent = s.error || T.network;
				})
				.catch(function () {
					fails++;
					error.textContent = T.network;
				})
				.then(function () {
					busy = false;
					if (state && state.state === "running" && fails < 5) {
						setTimeout(function () {
							run("step");
						}, fails ? 5000 : 300);
					}
				});
		}
		Array.prototype.forEach.call(root.querySelectorAll("[data-do]"), function (b) {
			b.addEventListener("click", function () {
				var what = b.getAttribute("data-do");
				if (what === "start" && !confirm(T.orders_confirm)) return;
				// Пауза діє одразу, не чекаючи кінця частини
				if (what === "stop") {
					state = null;
					call("stop").then(draw);
					return;
				}
				fails = 0;
				run(what);
			});
		});
		run("state");
	}

	if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
	else init();
})();
