# Avvio locale

## Installazione iniziale

Eseguire questi comandi dalla cartella principale del progetto. L’installazione e la configurazione iniziale vanno fatte una sola volta:

    cd backend
    composer install
    cp -n .env.example .env
    touch database/database.sqlite
    php artisan key:generate
    php artisan migrate
    npm install
    cd ../frontend
    npm install

`cp -n` non sovrascrive un eventuale file `.env` già presente. Il backend usa SQLite in locale.
Genera o usa la tua GOOGLE_BOOKS_API_KEY.

## Avvio dell’applicazione

Aprire quattro terminali separati dalla cartella principale del progetto e lasciare attivo ogni processo.

**Terminale 1 — API Laravel:** eseguire `cd backend` e poi `php artisan serve`. L’API sarà disponibile su `http://127.0.0.1:8000`.

**Terminale 2 — frontend React:** eseguire `cd frontend` e poi `npm run dev`. Aprire l’indirizzo mostrato da Vite, normalmente `http://localhost:5173`.

**Terminale 3 — coda Laravel:** eseguire `cd backend` e poi `php artisan queue:work`. Questo processo completa in background le importazioni dei libri avviate dalle ricerche.

**Terminale 4 — attività programmate:** eseguire `cd backend` e poi `php artisan schedule:work`. Questo processo mantiene attive le sincronizzazioni giornaliere di articoli e classifiche.

## Caricamento iniziale dei contenuti

❗️ IMPORTANTE ⬇️
Le sincronizzazioni automatiche sono programmate una volta al giorno. Per caricare o aggiornare i contenuti della home e le news, aprire un altro terminale ed eseguire, dalla cartella principale del progetto:

    cd backend
    php artisan articles:fetch
    php artisan books:sync-popular
    php artisan books:sync-newest

Questi comandi richiedono una connessione Internet per accedere ai feed e ai servizi esterni.
