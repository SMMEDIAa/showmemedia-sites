/* Tres Agaves Mexican Restaurant - site script. Built by ShowMeMedia. */
(function () {
  "use strict";

  // Hours from Tres Agaves' Clover ordering page (Central time). 0 = Sunday.
  var HOURS = {0: [11, 21], 1: null, 2: [11, 21], 3: [11, 21], 4: [11, 21], 5: [11, 22], 6: [11, 22]};
  var DAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];

  function fmt(h) {
    var ampm = h >= 12 ? "PM" : "AM";
    var hh = h % 12 === 0 ? 12 : h % 12;
    return hh + " " + ampm;
  }

  function centralNow() {
    try {
      var parts = new Intl.DateTimeFormat("en-US", {
        timeZone: "America/Chicago", weekday: "short", hour: "numeric", minute: "numeric", hour12: false
      }).formatToParts(new Date());
      var map = {};
      parts.forEach(function (p) { map[p.type] = p.value; });
      var day = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"].indexOf(map.weekday);
      var hour = parseInt(map.hour, 10) % 24;
      return {day: day, mins: hour * 60 + parseInt(map.minute, 10)};
    } catch (e) {
      var d = new Date();
      return {day: d.getDay(), mins: d.getHours() * 60 + d.getMinutes()};
    }
  }

  function status() {
    var now = centralNow();
    var today = HOURS[now.day];
    if (today && now.mins >= today[0] * 60 && now.mins < today[1] * 60) {
      return {open: true, day: now.day, text: "Open now until " + fmt(today[1])};
    }
    // Find the next opening
    for (var i = 0; i < 8; i++) {
      var d = (now.day + i) % 7;
      var h = HOURS[d];
      if (!h) continue;
      if (i === 0 && now.mins >= h[0] * 60) continue;
      var when = i === 0 ? "today" : (i === 1 ? "tomorrow" : DAYS[d]);
      return {open: false, day: now.day, text: "Closed now. Opens " + when + " at " + fmt(h[0])};
    }
    return {open: false, day: now.day, text: "Closed now"};
  }

  var s = status();
  document.querySelectorAll("[data-open-now]").forEach(function (el) {
    var t = el.querySelector("[data-open-text]") || el;
    t.textContent = s.text;
    el.classList.toggle("is-closed", !s.open);
    el.hidden = false;
  });
  document.querySelectorAll("[data-today-hours]").forEach(function (el) {
    var h = HOURS[s.day];
    el.textContent = h ? "Open today " + fmt(h[0]) + " to " + fmt(h[1]) : "Closed today (Monday). Open Tuesday at 11 AM";
  });
  document.querySelectorAll(".hours li[data-days]").forEach(function (li) {
    var days = li.getAttribute("data-days").split(",").map(Number);
    if (days.indexOf(s.day) !== -1) li.classList.add("today");
  });

  // Mobile menu
  var toggle = document.querySelector(".menu-toggle");
  var mnav = document.getElementById("mobile-nav");
  if (toggle && mnav) {
    toggle.addEventListener("click", function () {
      var open = toggle.getAttribute("aria-expanded") === "true";
      toggle.setAttribute("aria-expanded", String(!open));
      mnav.hidden = open;
    });
    mnav.addEventListener("click", function (e) {
      if (e.target.closest("a")) { toggle.setAttribute("aria-expanded", "false"); mnav.hidden = true; }
    });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && !mnav.hidden) { mnav.hidden = true; toggle.setAttribute("aria-expanded", "false"); toggle.focus(); }
    });
  }

  // Phone action bar: show once the hero's buttons have scrolled away; hide where its actions are already on screen.
  var bar = document.querySelector(".actionbar");
  if (bar && "IntersectionObserver" in window) {
    var watched = document.querySelectorAll("[data-bar-hide]");
    var visible = new Set();
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { if (en.isIntersecting) visible.add(en.target); else visible.delete(en.target); });
      bar.classList.toggle("is-shown", visible.size === 0);
      bar.setAttribute("aria-hidden", visible.size === 0 ? "false" : "true");
      bar.querySelectorAll("a").forEach(function (a) { a.tabIndex = visible.size === 0 ? 0 : -1; });
    }, {threshold: 0});
    watched.forEach(function (el) { io.observe(el); });
  } else if (bar) {
    bar.classList.add("is-shown");
  }

  // Hide any photo that fails to load (e.g. removed from Clover) so no broken image shows.
  document.querySelectorAll("img[data-clover]").forEach(function (img) {
    function hide() {
      var box = img.closest("[data-photo-box]") || img.parentElement;
      if (box) box.style.display = "none";
    }
    if (img.loading !== "lazy" && img.complete && img.naturalWidth === 0) hide();
    img.addEventListener("error", hide);
  });

  // Menu page: search and active category chip
  var search = document.getElementById("menu-search");
  if (search) {
    var rows = Array.prototype.slice.call(document.querySelectorAll(".row"));
    var cats = Array.prototype.slice.call(document.querySelectorAll(".cat"));
    var empty = document.getElementById("no-results");
    var count = document.getElementById("search-count");
    var norm = function (t) { return t.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, ""); };
    rows.forEach(function (r) { r._t = norm(r.textContent); });
    search.addEventListener("input", function () {
      var q = norm(search.value.trim());
      var shown = 0;
      rows.forEach(function (r) { var ok = !q || r._t.indexOf(q) !== -1; r.hidden = !ok; if (ok) shown++; });
      cats.forEach(function (c) { c.hidden = !c.querySelector(".row:not([hidden])"); });
      empty.hidden = shown !== 0;
      count.textContent = q ? shown + (shown === 1 ? " dish matches" : " dishes match") : "";
    });
  }
  var chips = document.querySelectorAll(".chips a");
  if (chips.length && "IntersectionObserver" in window) {
    var byId = {};
    chips.forEach(function (c) { byId[c.getAttribute("href").slice(1)] = c; });
    var cio = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (!en.isIntersecting) return;
        chips.forEach(function (c) { c.classList.remove("is-active"); c.removeAttribute("aria-current"); });
        var c = byId[en.target.id];
        if (c) {
          c.classList.add("is-active");
          c.setAttribute("aria-current", "true");
          var sc = c.parentElement;
          var left = c.offsetLeft - sc.clientWidth / 2 + c.clientWidth / 2;
          sc.scrollTo({left: left, behavior: matchMedia("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth"});
        }
      });
    }, {rootMargin: "-30% 0px -65% 0px"});
    document.querySelectorAll(".cat").forEach(function (c) { cio.observe(c); });
  }

  var y = document.getElementById("year");
  if (y) y.textContent = new Date().getFullYear();
})();
