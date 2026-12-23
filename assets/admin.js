(function(){
  var C = AYAF;

  /* ---- Utilities ---- */
  function ajax(action, data, method) {
    method = method || "POST";
    var fd = new FormData();
    fd.append("action", action);
    fd.append("nonce", C.nonce);
    if (data) { Object.keys(data).forEach(function(k){ fd.append(k, data[k]); }); }
    return fetch(C.ajaxUrl, { method: method, body: fd }).then(function(r){ return r.json(); });
  }

  function toast(msg, type) {
    type = type || "success";
    var el = document.createElement("div");
    el.className = "ayaf-toast ayaf-toast-" + type;
    el.textContent = msg;
    document.getElementById("ayaf-toast-container").appendChild(el);
    setTimeout(function(){ el.classList.add("ayaf-toast-out"); setTimeout(function(){ el.remove(); }, 300); }, 3000);
  }

  function btnLoad(btn, loading) {
    if (!btn) return;
    if (loading) { btn.classList.add("ayaf-btn-loading"); btn.disabled = true; }
    else { btn.classList.remove("ayaf-btn-loading"); btn.disabled = false; }
  }

  function escHtml(s) { if (!s) return ""; var d = document.createElement("div"); d.appendChild(document.createTextNode(s)); return d.innerHTML.replace(/"/g, "&quot;").replace(/'/g, "&#39;"); }
  function trunc(s, n) { if (!s) return ""; return s.length > n ? s.substring(0, n) + "\u2026" : s; }

  /* ---- Button ripple effect ---- */
  document.addEventListener("mousedown", function(e) {
    var btn = e.target.closest(".ayaf-btn, .ayaf-page-btn");
    if (btn) {
      var r = btn.getBoundingClientRect();
      btn.style.setProperty("--x", ((e.clientX - r.left) / r.width * 100) + "%");
      btn.style.setProperty("--y", ((e.clientY - r.top) / r.height * 100) + "%");
    }
  });

  /* ---- Tabs ---- */
  var tabs = document.querySelectorAll(".ayaf-tab");
  for (var i = 0; i < tabs.length; i++) {
    (function(tab) {
      tab.addEventListener("click", function() {
        var allTabs = document.querySelectorAll(".ayaf-tab");
        var allContent = document.querySelectorAll(".ayaf-tab-content");
        for (var j = 0; j < allTabs.length; j++) allTabs[j].classList.remove("ayaf-tab-active");
        for (var k = 0; k < allContent.length; k++) allContent[k].classList.remove("ayaf-tab-content-active");
        tab.classList.add("ayaf-tab-active");
        var target = document.getElementById("ayaf-tab-" + tab.getAttribute("data-tab"));
        if (target) target.classList.add("ayaf-tab-content-active");
        if (tab.getAttribute("data-tab") === "changelog") loadLog();
        if (tab.getAttribute("data-tab") === "browse") loadBrowse();
        if (tab.getAttribute("data-tab") === "settings") loadSettings();
      });
    })(tabs[i]);
  }

  document.addEventListener("click", function(e) {
    var link = e.target.closest("[data-ayaf-goto]");
    if (link) document.querySelector('.ayaf-tab[data-tab="' + link.getAttribute("data-ayaf-goto") + '"]').click();
  });

  /* ==== BULK PROCESS ==== */
  var running = false, stopped = false;

  function updateBulkUI() {
    var el;
    el = document.getElementById("ayaf-offset"); if (el) el.textContent = C.stats.processed;
    var pct = C.total > 0 ? Math.min(100, Math.round(C.stats.processed / C.total * 100)) : 0;
    el = document.getElementById("ayaf-pct"); if (el) el.textContent = pct + "%";
    el = document.getElementById("ayaf-progress-bar"); if (el) el.style.width = pct + "%";
    el = document.getElementById("ayaf-processed"); if (el) el.textContent = C.stats.processed;
    el = document.getElementById("ayaf-title-filled"); if (el) el.textContent = C.stats.title_filled;
    el = document.getElementById("ayaf-desc-filled"); if (el) el.textContent = C.stats.desc_filled;
    el = document.getElementById("ayaf-kw-filled"); if (el) el.textContent = C.stats.kw_filled;
    el = document.getElementById("ayaf-skipped"); if (el) el.textContent = C.stats.skipped;
  }

  function setStatus(t) { var el = document.getElementById("ayaf-status"); if (el) el.textContent = t; }

  function processBatch() {
    if (stopped) { running = false; setStatus("Stopped. Processed " + C.stats.processed + " posts."); loadFailures(); btnLoad(document.getElementById("ayaf-start"), false); return; }
    if (C.stats.processed >= C.total) { running = false; setStatus("Done. All posts processed."); toast("Bulk processing complete!"); loadFailures(); btnLoad(document.getElementById("ayaf-start"), false); return; }
    setStatus("Processing batch (Processed " + C.stats.processed + " / " + C.total + ")...");
    ajax("ayaf_process_batch", { last_id: C.last_id }).then(function(json) {
      if (!json.success) { running = false; setStatus("Error: " + (json.data && json.data.message ? json.data.message : "Unknown")); loadFailures(); btnLoad(document.getElementById("ayaf-start"), false); return; }
      var d = json.data;
      C.last_id = d.last_id;
      C.stats.processed += d.batch_processed;
      C.stats.title_filled += d.batch_title_filled;
      C.stats.desc_filled += d.batch_desc_filled;
      C.stats.kw_filled += d.batch_kw_filled;
      C.stats.skipped += d.batch_skipped;
      updateBulkUI();
      if (d.done || d.batch_processed === 0) { running = false; setStatus("Done. All posts processed."); toast("Bulk processing complete!"); loadFailures(); btnLoad(document.getElementById("ayaf-start"), false); return; }
      processBatch();
    }).catch(function(err) {
      running = false; setStatus("Request failed: " + err.message + ". Click Start to retry."); loadFailures(); btnLoad(document.getElementById("ayaf-start"), false);
    });
  }

  var startBtn = document.getElementById("ayaf-start");
  if (startBtn) startBtn.addEventListener("click", function() {
    if (running) return; stopped = false; running = true; btnLoad(this, true); processBatch();
  });

  var stopBtn = document.getElementById("ayaf-stop");
  if (stopBtn) stopBtn.addEventListener("click", function() {
    stopped = true; setStatus("Stopping after current batch...");
    btnLoad(document.getElementById("ayaf-start"), false);
  });

  var resetBtn = document.getElementById("ayaf-reset");
  if (resetBtn) resetBtn.addEventListener("click", function() {
    var btn = this;
    if (!confirm("Reset progress counters? Already-filled fields won't be undone.")) return;
    btnLoad(btn, true);
    ajax("ayaf_reset_progress").then(function() {
      C.last_id = 0; C.stats = { processed:0, title_filled:0, desc_filled:0, kw_filled:0, skipped:0 };
      updateBulkUI(); setStatus("Progress reset."); toast("Progress reset.", "info"); loadFailures(); btnLoad(btn, false);
    });
  });

  var bulkDeleteBtn = document.getElementById("ayaf-bulk-delete");
  if (bulkDeleteBtn) {
    bulkDeleteBtn.addEventListener("click", function() {
      var btn = this;
      if (!confirm("Are you sure you want to delete ALL Yoast SEO titles, descriptions, and keyphrases for all enabled content types? This action CANNOT be undone.")) return;
      if (!confirm("WARNING: You are about to clear metadata across your entire site. Do you really want to proceed?")) return;
      btnLoad(btn, true);
      ajax("ayaf_bulk_delete_yoast_fields").then(function(json) {
        if (json.success) {
          toast("All Yoast values deleted successfully.", "success");
          C.last_id = 0;
          C.stats = { processed:0, title_filled:0, desc_filled:0, kw_filled:0, skipped:0 };
          updateBulkUI();
          setStatus("All Yoast values deleted.");
          loadFailures();
        } else {
          toast("Delete failed: " + (json.data && json.data.message || "Unknown"), "error");
        }
        btnLoad(btn, false);
      }).catch(function() {
        toast("Request failed.", "error");
        btnLoad(btn, false);
      });
    });
  }

  /* ==== CHANGE LOG ==== */
  var logFilter = "all";
  var logFieldFilter = document.getElementById("ayaf-log-field-filter");
  if (logFieldFilter) logFieldFilter.addEventListener("change", function() { logFilter = this.value; loadLog(); });

  var logClearBtn = document.getElementById("ayaf-log-clear");
  if (logClearBtn) logClearBtn.addEventListener("click", function() {
    var btn = this;
    if (!confirm("Clear the entire change log? This cannot be undone.")) return;
    btnLoad(btn, true);
    ajax("ayaf_clear_log").then(function() { toast("Log cleared.", "info"); loadLog(); btnLoad(btn, false); });
  });

  function loadLog() {
    var tbody = document.getElementById("ayaf-log-body");
    if (!tbody) return;
    tbody.innerHTML = '<tr><td colspan="7" class="ayaf-empty">Loading...</td></tr>';
    ajax("ayaf_get_log", { field: logFilter }).then(function(json) {
      if (!json.success || !json.data.length) { tbody.innerHTML = '<tr><td colspan="7" class="ayaf-empty">No changes logged yet.</td></tr>'; return; }
      var html = "";
      json.data.forEach(function(e, i) {
        var fieldLabel = e.field === "title" ? "SEO Title" : e.field === "metadesc" ? "Meta Desc" : "Keyphrase";
        var oldVal = e.old_value ? escHtml(trunc(e.old_value, 50)) : '<span class="ayaf-log-empty">(empty)</span>';
        var newVal = e.new_value ? escHtml(trunc(e.new_value, 50)) : '<span class="ayaf-log-empty">(empty)</span>';
        var editLink = e.id ? AYAF.ajaxUrl.replace("admin-ajax.php", "post.php") + "?post=" + parseInt(e.id, 10) + "&action=edit" : "#";
        html += '<tr data-idx="'+i+'">'
          + '<td>' + escHtml(e.timestamp) + '</td>'
          + '<td><a href="' + editLink + '" target="_blank">' + escHtml(trunc(e.title, 35)) + '</a></td>'
          + '<td>' + escHtml(e.type) + '</td>'
          + '<td>' + fieldLabel + '</td>'
          + '<td class="ayaf-log-old">' + oldVal + '</td>'
          + '<td class="ayaf-log-new">' + newVal + '</td>'
          + '<td><button class="ayaf-btn ayaf-btn-secondary ayaf-btn-sm ayaf-log-revert" data-idx="'+i+'" data-post-id="'+e.id+'" data-field="'+e.field+'" data-old="'+escHtml(e.old_value || "")+'">Revert</button></td>'
          + '</tr>';
      });
      tbody.innerHTML = html;
      bindLogReverts();
    });
  }

  function bindLogReverts() {
    var btns = document.querySelectorAll(".ayaf-log-revert");
    for (var i = 0; i < btns.length; i++) {
      btns[i].addEventListener("click", function() {
        var b = this;
        btnLoad(b, true);
        ajax("ayaf_revert_entry", {
          post_id: b.getAttribute("data-post-id"),
          field: b.getAttribute("data-field"),
          old_value: b.getAttribute("data-old")
        }).then(function(json) {
          if (json.success) { toast("Reverted successfully."); loadLog(); }
          else { toast("Revert failed: " + (json.data && json.data.message || "Unknown"), "error"); }
          btnLoad(b, false);
        }).catch(function() { toast("Revert request failed.", "error"); btnLoad(b, false); });
      });
    }
  }

  /* ==== BROWSE & EDIT ==== */
  var browseType = "all", browseStatus = "all", browseSearch = "", browsePage = 1;

  var browseTypeEl = document.getElementById("ayaf-browse-type");
  if (browseTypeEl) browseTypeEl.addEventListener("change", function() { browseType = this.value; browsePage = 1; loadBrowse(); });

  var browseStatusEl = document.getElementById("ayaf-browse-status");
  if (browseStatusEl) browseStatusEl.addEventListener("change", function() { browseStatus = this.value; browsePage = 1; loadBrowse(); });

  var searchTimer;
  var browseSearchEl = document.getElementById("ayaf-browse-search");
  if (browseSearchEl) browseSearchEl.addEventListener("input", function() {
    clearTimeout(searchTimer);
    var v = this.value;
    searchTimer = setTimeout(function(){ browseSearch = v; browsePage = 1; loadBrowse(); }, 350);
  });

  var browseRefreshBtn = document.getElementById("ayaf-browse-refresh");
  if (browseRefreshBtn) browseRefreshBtn.addEventListener("click", function() {
    var btn = this; btnLoad(btn, true); loadBrowse(function(){ btnLoad(btn, false); });
  });

  function loadBrowse(cb) {
    var tbody = document.getElementById("ayaf-browse-body");
    if (!tbody) { if (cb) cb(); return; }
    tbody.innerHTML = '<tr><td colspan="8" class="ayaf-empty">Loading...</td></tr>';
    ajax("ayaf_browse_posts", { type: browseType, status: browseStatus, search: browseSearch, paged: browsePage }).then(function(json) {
      if (!json.success || !json.data.posts.length) { tbody.innerHTML = '<tr><td colspan="8" class="ayaf-empty">No posts found.</td></tr>'; var pag = document.getElementById("ayaf-browse-pagination"); if (pag) pag.innerHTML = ""; if(cb) cb(); return; }
      var html = "";
      json.data.posts.forEach(function(p) {
        var typeCls = "ayaf-type-" + p.type;
        var statusCls = "ayaf-status-" + p.status;
        var titleVal = p.yoast.title ? escHtml(trunc(p.yoast.title, 40)) : '<span class="ayaf-field-empty">Empty</span>';
        var descVal = p.yoast.metadesc ? escHtml(trunc(p.yoast.metadesc, 40)) : '<span class="ayaf-field-empty">Empty</span>';
        var kwVal = p.yoast.focuskw ? escHtml(trunc(p.yoast.focuskw, 30)) : '<span class="ayaf-field-empty">Empty</span>';
        html += '<tr data-post-id="'+p.id+'">'
          + '<td>' + p.id + '</td>'
          + '<td title="'+escHtml(p.title)+'">' + escHtml(trunc(p.title, 45)) + '</td>'
          + '<td><span class="ayaf-type-badge '+typeCls+'">'+p.type+'</span></td>'
          + '<td><span class="ayaf-status-badge '+statusCls+'">'+p.status+'</span></td>'
          + '<td class="ayaf-field-val">'+titleVal+'</td>'
          + '<td class="ayaf-field-val">'+descVal+'</td>'
          + '<td class="ayaf-field-val">'+kwVal+'</td>'
          + '<td><button class="ayaf-btn ayaf-btn-primary ayaf-btn-sm ayaf-edit-btn" data-post-id="'+p.id+'">Edit</button> '
          + '<button class="ayaf-btn ayaf-btn-danger ayaf-btn-sm ayaf-delete-btn" data-post-id="'+p.id+'">Clear</button></td>'
          + '</tr>';
      });
      tbody.innerHTML = html;
      buildPagination(json.data.total_pages, json.data.page);
      bindEditButtons();
      bindDeleteButtons();
      if(cb) cb();
    }).catch(function(){ if(cb) cb(); });
  }

  function buildPagination(totalPages, current) {
    var el = document.getElementById("ayaf-browse-pagination");
    if (!el) return;
    if (totalPages <= 1) { el.innerHTML = ""; return; }
    var html = "";
    if (current > 1) html += '<button class="ayaf-page-btn" data-page="'+(current-1)+'">&laquo;</button>';
    var start = Math.max(1, current - 3), end = Math.min(totalPages, current + 3);
    for (var i = start; i <= end; i++) {
      html += '<button class="ayaf-page-btn '+(i===current?"ayaf-page-btn-active":"")+'" data-page="'+i+'">'+i+'</button>';
    }
    if (current < totalPages) html += '<button class="ayaf-page-btn" data-page="'+(current+1)+'">&raquo;</button>';
    el.innerHTML = html;
    var btns = el.querySelectorAll(".ayaf-page-btn");
    for (var j = 0; j < btns.length; j++) {
      btns[j].addEventListener("click", function() { browsePage = parseInt(this.getAttribute("data-page")); loadBrowse(); });
    }
  }

  function bindEditButtons() {
    var btns = document.querySelectorAll(".ayaf-edit-btn");
    for (var i = 0; i < btns.length; i++) {
      btns[i].addEventListener("click", function() {
        var postId = this.getAttribute("data-post-id");
        var clickedBtn = this;
        btnLoad(clickedBtn, true);
        ajax("ayaf_get_post_fields", { post_id: postId }).then(function(json) {
          if (!json.success) { toast("Failed to load post.", "error"); btnLoad(clickedBtn, false); return; }
          openModal(json.data);
          btnLoad(clickedBtn, false);
        });
      });
    }
  }

  function bindDeleteButtons() {
    var btns = document.querySelectorAll(".ayaf-delete-btn");
    for (var i = 0; i < btns.length; i++) {
      btns[i].addEventListener("click", function() {
        var postId = this.getAttribute("data-post-id");
        var clickedBtn = this;
        if (!confirm("Are you sure you want to clear all Yoast SEO fields for this item?")) return;
        btnLoad(clickedBtn, true);
        ajax("ayaf_delete_post_fields", { post_id: postId }).then(function(json) {
          if (json.success) {
            toast("Yoast fields cleared successfully.");
            loadBrowse();
          } else {
            toast("Delete failed: " + (json.data && json.data.message || "Unknown"), "error");
            btnLoad(clickedBtn, false);
          }
        }).catch(function() {
          toast("Request failed.", "error");
          btnLoad(clickedBtn, false);
        });
      });
    }
  }

  /* ==== MODAL ==== */
  function openModal(data) {
    document.getElementById("ayaf-edit-post-id").value = data.id;
    document.getElementById("ayaf-modal-title").textContent = "Edit: " + data.title;
    document.getElementById("ayaf-edit-title").value = data.yoast.title || "";
    document.getElementById("ayaf-edit-metadesc").value = data.yoast.metadesc || "";
    document.getElementById("ayaf-edit-focuskw").value = data.yoast.focuskw || "";
    updateCharCount("ayaf-edit-title", "ayaf-edit-title-count", 60);
    updateCharCount("ayaf-edit-metadesc", "ayaf-edit-metadesc-count", 155);
    document.getElementById("ayaf-modal-overlay").classList.add("ayaf-modal-open");
  }

  function closeModal() { document.getElementById("ayaf-modal-overlay").classList.remove("ayaf-modal-open"); }

  var modalClose = document.getElementById("ayaf-modal-close");
  if (modalClose) modalClose.addEventListener("click", closeModal);
  var modalCancel = document.getElementById("ayaf-modal-cancel");
  if (modalCancel) modalCancel.addEventListener("click", closeModal);
  var modalOverlay = document.getElementById("ayaf-modal-overlay");
  if (modalOverlay) modalOverlay.addEventListener("click", function(e) { if (e.target === this) closeModal(); });

  function updateCharCount(inputId, countId, limit) { updatePreview();
    var inp = document.getElementById(inputId);
    var cnt = document.getElementById(countId);
    if (!inp || !cnt) return;
    var v = inp.value.length;
    cnt.textContent = v;
    cnt.style.color = v > limit ? "#dc2626" : "#94a3b8";
  }

  function updatePreview() {
    document.getElementById("ayaf-serp-title").textContent = trunc(document.getElementById("ayaf-edit-title").value, 60) || "SEO title";
    document.getElementById("ayaf-serp-desc").textContent = trunc(document.getElementById("ayaf-edit-metadesc").value, 155) || "Meta description";
  }

  var editTitle = document.getElementById("ayaf-edit-title");
  if (editTitle) editTitle.addEventListener("input", function(){ updateCharCount("ayaf-edit-title", "ayaf-edit-title-count", 60); });
  var editDesc = document.getElementById("ayaf-edit-metadesc");
  if (editDesc) editDesc.addEventListener("input", function(){ updateCharCount("ayaf-edit-metadesc", "ayaf-edit-metadesc-count", 155); });

  var modalGenerate = document.getElementById("ayaf-modal-generate");
  if (modalGenerate) {
    modalGenerate.addEventListener("click", function() {
      var btn = this;
      var postId = document.getElementById("ayaf-edit-post-id").value;
      if (!postId) return;
      btnLoad(btn, true);
      ajax("ayaf_generate_post_fields", { post_id: postId }).then(function(json) {
        if (json.success) {
          document.getElementById("ayaf-edit-title").value = json.data.title || "";
          document.getElementById("ayaf-edit-metadesc").value = json.data.metadesc || "";
          document.getElementById("ayaf-edit-focuskw").value = json.data.focuskw || "";
          updateCharCount("ayaf-edit-title", "ayaf-edit-title-count", 60);
          updateCharCount("ayaf-edit-metadesc", "ayaf-edit-metadesc-count", 155);
          
          if (json.data.fallback) {
            toast("AI failed (" + json.data.ai_error + "). Fell back to Classic auto-fill.", "info");
          } else {
            toast("Fields generated via AI! Review and choose Save changes.");
          }
        } else {
          toast("Generation failed: " + (json.data && json.data.message || "Unknown"), "error");
        }
        btnLoad(btn, false);
      }).catch(function() {
        toast("Generation request failed.", "error");
        btnLoad(btn, false);
      });
    });
  }

  var modalSave = document.getElementById("ayaf-modal-save");
  if (modalSave) modalSave.addEventListener("click", function() {
    var btn = this;
    var postId = document.getElementById("ayaf-edit-post-id").value;
    btnLoad(btn, true);
    ajax("ayaf_save_fields", {
      post_id: postId,
      title: document.getElementById("ayaf-edit-title").value,
      metadesc: document.getElementById("ayaf-edit-metadesc").value,
      focuskw: document.getElementById("ayaf-edit-focuskw").value
    }).then(function(json) {
      if (json.success) { toast("Saved successfully."); closeModal(); loadBrowse(); }
      else { toast("Save failed: " + (json.data && json.data.message || "Unknown"), "error"); }
      btnLoad(btn, false);
    }).catch(function() { toast("Save request failed.", "error"); btnLoad(btn, false); });
  });

  /* ==== SETTINGS ==== */
  function loadSettings() {
    var engineEl = document.getElementById("ayaf-setting-engine");
    var pageEl = document.getElementById("ayaf-opt-page");
    var productEl = document.getElementById("ayaf-opt-product");
    var urlEl = document.getElementById("ayaf-custom-url");
    var keyEl = document.getElementById("ayaf-custom-key");
    var modelEl = document.getElementById("ayaf-custom-model");
    if (!engineEl) return;

    ajax("ayaf_get_settings").then(function(json) {
      if (json.success) {
        engineEl.value = json.data.engine;
        if (pageEl) pageEl.checked = json.data.post_types.indexOf("page") !== -1;
        if (productEl) productEl.checked = json.data.post_types.indexOf("product") !== -1;
        if (urlEl) urlEl.value = json.data.url || "";
        if (keyEl) keyEl.value = json.data.key || "";
        if (modelEl) modelEl.value = json.data.model || "";
        
        var customFields = document.getElementById("ayaf-custom-api-fields");
        if (customFields) customFields.style.display = json.data.engine === "custom_api" ? "block" : "none";
      }
    });
  }

  var engineEl = document.getElementById("ayaf-setting-engine");
  if (engineEl) {
    engineEl.addEventListener("change", function() {
      var customFields = document.getElementById("ayaf-custom-api-fields");
      if (customFields) {
        customFields.style.display = this.value === "custom_api" ? "block" : "none";
      }
    });
  }

  var verifyBtn = document.getElementById("ayaf-verify-custom");
  if (verifyBtn) {
    verifyBtn.addEventListener("click", function() {
      var statusEl = document.getElementById("ayaf-verify-status");
      var url = document.getElementById("ayaf-custom-url").value;
      var key = document.getElementById("ayaf-custom-key").value;
      var model = document.getElementById("ayaf-custom-model").value;

      if (!url || !key || !model) {
        statusEl.textContent = "Please fill in all Custom API fields first.";
        statusEl.style.color = "#dc2626";
        return;
      }

      btnLoad(verifyBtn, true);
      statusEl.textContent = "Verifying connection...";
      statusEl.style.color = "#64748b";

      ajax("ayaf_verify_custom_api", { url: url, key: key, model: model }).then(function(json) {
        if (json.success) {
          statusEl.textContent = json.data.message;
          statusEl.style.color = "#059669";
          toast("Configuration verified!");
        } else {
          statusEl.textContent = "Verification failed: " + (json.data && json.data.message || "Unknown error");
          statusEl.style.color = "#dc2626";
          toast("Verification failed.", "error");
        }
        btnLoad(verifyBtn, false);
      }).catch(function() {
        statusEl.textContent = "Verification request failed.";
        statusEl.style.color = "#dc2626";
        btnLoad(verifyBtn, false);
      });
    });
  }

  var settingsForm = document.getElementById("ayaf-settings-form");
  if (settingsForm) {
    settingsForm.addEventListener("submit", function(e) {
      e.preventDefault();
      var btn = document.getElementById("ayaf-save-settings");
      btnLoad(btn, true);

      var engine = document.getElementById("ayaf-setting-engine").value;
      var postTypes = ["post"];
      var pageEl = document.getElementById("ayaf-opt-page");
      var productEl = document.getElementById("ayaf-opt-product");
      if (pageEl && pageEl.checked) postTypes.push("page");
      if (productEl && productEl.checked) postTypes.push("product");

      var url = document.getElementById("ayaf-custom-url").value;
      var key = document.getElementById("ayaf-custom-key").value;
      var model = document.getElementById("ayaf-custom-model").value;

      ajax("ayaf_save_settings", {
        engine: engine,
        post_types: postTypes.join(","),
        url: url,
        key: key,
        model: model
      }).then(function(json) {
        if (json.success) {
          toast("Settings saved successfully.");
          ajax("ayaf_get_total_eligible").then(function(res) {
            if (res.success) {
              C.total = res.data.total;
              var totalEl = document.getElementById("ayaf-total-posts");
              if (totalEl) totalEl.textContent = C.total;
              var totalProgEl = document.getElementById("ayaf-total-prog");
              if (totalProgEl) totalProgEl.textContent = C.total;
              updateBulkUI();
            }
          });
        } else {
          toast("Save failed: " + (json.data && json.data.message || "Unknown"), "error");
        }
        btnLoad(btn, false);
      }).catch(function() {
        toast("Request failed.", "error");
        btnLoad(btn, false);
      });
    });
  }

  /* ==== FAILURES ==== */
  function loadFailures() {
    var card = document.getElementById("ayaf-failures-card");
    if (!card) return;
    ajax("ayaf_get_failures").then(function(json) {
      if (json.success && json.data.length > 0) {
        card.style.display = "block";
        document.getElementById("ayaf-failure-count").textContent = json.data.length;
        var tbody = document.getElementById("ayaf-failures-list");
        var html = "";
        json.data.forEach(function(f) {
          html += '<tr>'
            + '<td>' + f.id + '</td>'
            + '<td>' + escHtml(f.title) + '</td>'
            + '<td class="ayaf-error-text">' + escHtml(f.error || "Unknown error") + '</td>'
            + '</tr>';
        });
        tbody.innerHTML = html;
      } else {
        card.style.display = "none";
      }
    });
  }

  var retryFailuresBtn = document.getElementById("ayaf-retry-failures");
  var retryingFailures = false;

  function processFailedBatch() {
    if (stopped) { retryingFailures = false; setStatus("Retry stopped."); btnLoad(retryFailuresBtn, false); return; }
    setStatus("Retrying failed items...");
    ajax("ayaf_process_failed_batch").then(function(json) {
      if (!json.success) { retryingFailures = false; setStatus("Error: " + (json.data && json.data.message || "Unknown")); btnLoad(retryFailuresBtn, false); return; }
      var d = json.data;
      C.stats.processed += d.batch_processed;
      C.stats.title_filled += d.batch_title_filled;
      C.stats.desc_filled += d.batch_desc_filled;
      C.stats.kw_filled += d.batch_kw_filled;
      updateBulkUI();
      loadFailures();
      
      if (d.done) {
        retryingFailures = false;
        setStatus("All failed items retried successfully!");
        toast("Retry complete!");
        btnLoad(retryFailuresBtn, false);
      } else {
        processFailedBatch();
      }
    }).catch(function(err) {
      retryingFailures = false;
      setStatus("Retry request failed: " + err.message);
      btnLoad(retryFailuresBtn, false);
    });
  }

  if (retryFailuresBtn) {
    retryFailuresBtn.addEventListener("click", function() {
      if (retryingFailures) return;
      stopped = false;
      retryingFailures = true;
      btnLoad(this, true);
      processFailedBatch();
    });
  }

  var clearFailuresBtn = document.getElementById("ayaf-clear-failures");
  if (clearFailuresBtn) {
    clearFailuresBtn.addEventListener("click", function() {
      var btn = this;
      if (!confirm("Clear the list of failed items? This won't affect any saved SEO data.")) return;
      btnLoad(btn, true);
      ajax("ayaf_clear_failures").then(function() {
        toast("Failures list cleared.", "info");
        loadFailures();
        btnLoad(btn, false);
      });
    });
  }

  /* ==== INIT ==== */
  updateBulkUI();
  loadFailures();
})();
