/* ShowMeMedia sub-pages: nav background on scroll, phone menu, phone action bar */
(() => {
  const nav = document.getElementById("nav"), mbtn = document.getElementById("menu-btn"), sheet = document.getElementById("sheet");
  const onScroll = () => nav.classList.toggle("solid", window.scrollY > 40 || !sheet.hidden);
  onScroll(); window.addEventListener("scroll", onScroll, { passive: true });
  const setMenu = open => { mbtn.setAttribute("aria-expanded", String(open)); sheet.hidden = !open; document.body.style.overflow = open ? "hidden" : ""; onScroll(); };
  mbtn.addEventListener("click", () => setMenu(sheet.hidden));
  sheet.addEventListener("click", e => { if (e.target.closest("a")) setMenu(false); });
  document.addEventListener("keydown", e => { if (e.key === "Escape" && !sheet.hidden) { setMenu(false); mbtn.focus(); } });
})();
