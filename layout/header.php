<?php
// inventory/layout/header.php
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory</title>

  <!-- Tailwind (CDN) -->
  <script src="https://cdn.tailwindcss.com"></script>
  <!-- Lucide icons (CDN) -->
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>

  <style>
    /* Shared look & feel (adapted from your supplier screen) */
    .glass {
      backdrop-filter: blur(10px);
      background: rgba(255, 255, 255, .7);
    }
    .gradient-bar {
      background: linear-gradient(135deg, #3b82f6, #06b6d4);
      box-shadow: 0 8px 20px rgba(2, 6, 23, .15);
    }
    .card {
      background: #fff;
      border-radius: 1rem;
      box-shadow: 0 12px 24px rgba(2, 6, 23, .06), 0 2px 8px rgba(2, 6, 23, .08);
    }
    .dept-btn {
      display: inline-flex;
      align-items: center;
      gap: .5rem;
      padding: .5rem .75rem;
      border-radius: .75rem;
      font-weight: 600;
      font-size: .9rem;
      white-space: nowrap;
    }
    .dept-btn:hover {
      background: #e2e8f0;
    }
    .dept-btn-active {
      background: #0f172a;
      color: #fff;
    }

    .sub-nav {
      display: flex;
      gap: .25rem;
      flex-wrap: nowrap;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      scrollbar-width: thin;
    }
    .sub-nav-btn {
      padding: .25rem .5rem;
      border-radius: .5rem;
      border: 1px solid transparent;
      font-weight: 600;
      font-size: .85rem;
      line-height: 1.1;
      white-space: nowrap;
      color: #0f172a;
    }
    .sub-nav-btn:hover {
      background: #e2e8f0;
    }
    .sub-nav-btn-active {
      background: #0f172a;
      color: #fff;
    }

    .btn {
      display: inline-flex;
      align-items: center;
      gap: .4rem;
      padding: .45rem .7rem;
      font-weight: 600;
      border-radius: .75rem;
      border: 1px solid #cbd5e1;
      background: #fff;
      font-size: .9rem;
    }
    .btn:hover { background: #e2e8f0; }
    .btn-primary {
      background: #0f172a;
      color: #fff;
      border-color: #0f172a;
    }
    .btn-primary:hover { opacity: .9; }

    @media (max-width: 480px) {
      .card { border-radius: .75rem; }
    }
  </style>
</head>
<body class="bg-slate-50 min-h-screen">
  <div class="min-h-screen flex flex-col">
