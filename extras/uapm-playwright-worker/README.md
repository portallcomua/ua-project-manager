# UA Cloud Agent — Playwright Browser Worker

Мікросервіс для реальної візуальної перевірки сторінок WordPress (desktop + mobile 390x844, overflow-перевірка, консольні помилки JS/CSS).

## Запуск (Docker / Render / Railway / VPS)
1. Встановіть змінну середовища `WORKER_TOKEN=ваш_довгий_секретний_токен`.
2. Запустіть контейнер (`PORT=8080`).
3. У WordPress (**UA Project Manager → UA Cloud Agent AI**) вкажіть:
   - **URL воркера браузера:** `https://your-worker-domain.com/inspect`
   - **Bearer-токен воркера браузера:** ваш `WORKER_TOKEN`.
