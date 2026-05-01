/* layout.js – shared sidebar behaviour */
(function () {
  "use strict";

  const APP_BASE = window.location.pathname.split("/front-end/")[0] || "";
  const BASE_URL = `${window.location.origin}${APP_BASE}/back-end/api`;

  const PAGE = location.pathname.split("/").pop() || "dashboard.html";
  const isLoginPage = PAGE === "login.html";
  const navStateKey = "superadmin_userManagementOpen";
  if (!isLoginPage && PAGE === "revenue.html") {
    location.href = "dashboard.html";
  }
  function clearAuthState() {
    if (localStorage.getItem("userRole") === "superadmin") {
      localStorage.removeItem("isAuthenticated");
      localStorage.removeItem("userRole");
      localStorage.removeItem("displayName");
      localStorage.removeItem("userEmail");
      localStorage.removeItem("accountId");
    }
  }
  const roleLabels = {
    admin: "Admin",
    superadmin: "Super Admin"
  };

  // ── auth guard ──
  if (!localStorage.getItem("isAuthenticated") && !isLoginPage) {
    location.href = "login.html";
  }
  if (!isLoginPage && localStorage.getItem("userRole") !== "superadmin") {
    clearAuthState();
    location.href = "login.html";
  }

  // ── inject sidebar ──
  const displayName = localStorage.getItem("displayName") || "Super Admin";
  const userRole = "superadmin";
  const displayRole = roleLabels[userRole] || userRole;

  function navLink(href, label, svgPath) {
    const active = PAGE === href ? "active" : "";
    return `
      <a href="${href}" class="nav-link ${active}">
        <svg fill="none" viewBox="0 0 20 20" stroke="currentColor" width="20" height="20">
          ${svgPath}
        </svg>
        ${label}
      </a>`;
  }

  function navGroup(label, svgPath, links) {
    const isActive = links.some(link => link.href === PAGE);
    const savedState = sessionStorage.getItem(navStateKey);
    const isOpen = isActive || savedState === "true";
    const activeClass = `${isActive ? "active" : ""} ${isOpen ? "open" : ""}`.trim();
    const childLinks = links.map(link => `
      <a href="${link.href}" class="nav-sublink ${PAGE === link.href ? "active" : ""}">${link.label}</a>
    `).join("");

    return `
      <div class="nav-group ${activeClass}">
        <button type="button" class="nav-link nav-group-toggle">
          <span class="nav-group-label">
            <svg fill="none" viewBox="0 0 20 20" stroke="currentColor" width="20" height="20">
              ${svgPath}
            </svg>
            <span>${label}</span>
          </span>
          <svg class="nav-group-chevron" fill="none" viewBox="0 0 16 16" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6l4 4 4-4"/>
          </svg>
        </button>
        <div class="nav-group-menu">
          ${childLinks}
        </div>
      </div>`;
  }

  const sidebarHTML = `
<aside class="sidebar">
  <div class="sidebar-brand"><h1>UbeCakeHouse</h1></div>
  <nav class="sidebar-nav">
    ${navLink("dashboard.html", "Dashboard", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>')}
    ${navLink("orders.html", "View Reservations", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>')}
    ${navLink("menu.html", "Menu", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h12M4 10h12M4 14h8"/>')}
    ${navGroup("User Management", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5V18a4 4 0 00-5-3.87M17 20H7m10 0v-2c0-.653-.126-1.277-.356-1.848M7 20H2V18a4 4 0 015-3.87M7 20v-2c0-.653.126-1.277.356-1.848m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm-8 3a3 3 0 100-6 3 3 0 000 6z"/>', [
      { href: "customers.html", label: "Customers" },
      { href: "staff.html", label: "Staff" },
      { href: "admins.html", label: "Admins" }
    ])}
    ${navLink("activity-log.html", "Activity Log", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/>')}
    ${navLink("about.html", "About", '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>')}
  </nav>
  <div class="sidebar-user">
    <div class="user-dropdown" id="user-dropdown">
      <button onclick="location.href='profile.html'">
        <svg width="16" height="16" fill="none" viewBox="0 0 16 16" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 8a3 3 0 100-6 3 3 0 000 6zm-5 7a5 5 0 0110 0"/>
        </svg>
        My Profile
      </button>
      <button class="danger" id="logout-btn">
        <svg width="16" height="16" fill="none" viewBox="0 0 16 16">
          <path d="M6 14H3.333A1.333 1.333 0 012 12.667V3.333A1.333 1.333 0 013.333 2H6" stroke="#E7000B" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.333"/>
          <path d="M10.667 11.333L14 8l-3.333-3.334" stroke="#E7000B" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.333"/>
          <path d="M14 8H6" stroke="#E7000B" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.333"/>
        </svg>
        Log Out
      </button>
    </div>
    <button class="sidebar-user-btn" id="user-toggle">
      <div class="avatar" id="user-avatar">${displayName.charAt(0)}</div>
      <div class="sidebar-user-info">
        <div class="name" id="user-name">${displayName}</div>
        <div class="role" id="user-role">${displayRole}</div>
      </div>
      <svg width="16" height="16" fill="none" viewBox="0 0 16 16" stroke="currentColor" id="user-chevron">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6l4 4 4-4"/>
      </svg>
    </button>
  </div>
</aside>`;

  document.body.insertAdjacentHTML("afterbegin", sidebarHTML);
  const topbarTitle = document.querySelector(".topbar h2");
  if (topbarTitle && topbarTitle.textContent.trim() === "Admin" && userRole === "superadmin") {
    topbarTitle.textContent = "Super Admin";
  }

  // ── dropdown ──
  const toggle = document.getElementById("user-toggle");
  const dropdown = document.getElementById("user-dropdown");
  const chevron = document.getElementById("user-chevron");
  const navGroupToggles = document.querySelectorAll(".nav-group-toggle");

  toggle.addEventListener("click", function (e) {
    e.stopPropagation();
    dropdown.classList.toggle("open");
    chevron.style.transform = dropdown.classList.contains("open") ? "rotate(180deg)" : "";
  });

  document.addEventListener("click", function () {
    dropdown.classList.remove("open");
    chevron.style.transform = "";
  });

  navGroupToggles.forEach(function (groupToggle) {
    groupToggle.addEventListener("click", function () {
      const group = groupToggle.closest(".nav-group");
      if (!group) {
        return;
      }

      group.classList.toggle("open");
      sessionStorage.setItem(navStateKey, group.classList.contains("open") ? "true" : "false");
    });
  });

  // ── logout ──
  document.getElementById("logout-btn").addEventListener("click", function () {
    fetch(`${BASE_URL}/admin/logout.php`, {
      method: "POST",
      credentials: "same-origin"
    }).catch(() => null).finally(() => {
      clearAuthState();
      location.href = "login.html";
    });
  });

  async function syncSuperAdminAccess() {
    if (isLoginPage) {
      return;
    }

    try {
      const response = await fetch(`${BASE_URL}/admin/profile.php`, {
        credentials: "same-origin"
      });
      const data = await response.json();

      if (data.status !== "success") {
        if (data.message === "Unauthorized. Please log in.") {
          clearAuthState();
          location.href = "login.html";
        }
        return;
      }

      if (data.profile?.role !== "superadmin") {
        clearAuthState();
        location.href = "login.html";
        return;
      }

      const fullName = [data.profile.first_name || "", data.profile.last_name || ""].filter(Boolean).join(" ") || "Super Admin";
      localStorage.setItem("isAuthenticated", "true");
      localStorage.setItem("userRole", "superadmin");
      localStorage.setItem("displayName", fullName);
      localStorage.setItem("userEmail", data.profile.email || "");
      localStorage.setItem("accountId", String(data.profile.admin_account_id || ""));
    } catch (error) {
      console.error(error);
      if (!localStorage.getItem("isAuthenticated")) {
        clearAuthState();
        location.href = "login.html";
      }
    }
  }

  syncSuperAdminAccess();

  window.setupAdminAutoRefresh = function (callback, options = {}) {
    const intervalMs = Number(options.intervalMs || 5000);
    const shouldRefresh = typeof options.shouldRefresh === "function" ? options.shouldRefresh : () => true;
    let timerId = null;
    let isRefreshing = false;
    let needsAnotherPass = false;

    async function runRefresh() {
      if (isRefreshing) {
        needsAnotherPass = true;
        return;
      }

      if (document.hidden || !shouldRefresh()) {
        return;
      }

      isRefreshing = true;

      try {
        await callback();
      } finally {
        isRefreshing = false;

        if (needsAnotherPass) {
          needsAnotherPass = false;
          runRefresh();
        }
      }
    }

    function start() {
      if (timerId !== null) {
        return;
      }

      timerId = window.setInterval(runRefresh, intervalMs);
    }

    function stop() {
      if (timerId === null) {
        return;
      }

      window.clearInterval(timerId);
      timerId = null;
    }

    document.addEventListener("visibilitychange", function () {
      if (document.hidden) {
        stop();
        return;
      }

      runRefresh();
      start();
    });

    window.addEventListener("beforeunload", stop);

    start();

    return { start, stop, refreshNow: runRefresh };
  };
})();
