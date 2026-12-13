// Startup file for the cPanel "Setup Node.js App" (Passenger). The deploy workflow uploads it
// as start.js in the application root, next to app/ (the contents of .next/standalone).
//
// The Next.js bundle lives in app/ because cPanel's Node.js selector reserves the name
// node_modules in the application root for a symlink to its own virtual environment;
// app/node_modules is an ordinary folder and is found by app/server.js as usual.
//
// Set API_BASE_URL (e.g. https://erp.example.lk/backend) in the cPanel app's environment
// variables. Restart by changing tmp/restart.txt, which the workflow does on every deploy.

// A shell may export HOSTNAME as the machine name; Next.js would then bind to that interface.
process.env.HOSTNAME = "127.0.0.1";

// eslint-disable-next-line @typescript-eslint/no-require-imports -- Passenger loads this startup file as CommonJS.
require("./app/server.js");
