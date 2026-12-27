### Security

- **Inertia DevTools.** Request recording and the `/_inertia/devtools` endpoints are now off unless `INERTIA_DEVTOOLS_ENABLED=true`. Before, an install that kept `APP_ENV=local` from `.env.example` recorded every request and served the entries without authentication.
