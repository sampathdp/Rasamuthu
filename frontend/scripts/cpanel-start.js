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

// Restart on deploy without relying on the host: the workflow writes tmp/restart.txt last, after
// every file of the new build is uploaded. Some Node.js hosts never act on that file and keep the
// old process (and the pages it holds in memory) alive, so the site serves a build whose files are
// already deleted. When the file changes, exit; Passenger / LiteSpeed start a fresh process, which
// loads the new build, on the next request.
// eslint-disable-next-line @typescript-eslint/no-require-imports -- CommonJS startup file.
const fs = require("fs");
// eslint-disable-next-line @typescript-eslint/no-require-imports -- CommonJS startup file.
const path = require("path");

const marker = path.join(__dirname, "tmp", "restart.txt");
const readMarker = () => {
  try {
    return fs.readFileSync(marker, "utf8").trim();
  } catch {
    return "";
  }
};
const startedWith = readMarker();
setInterval(() => {
  if (readMarker() !== startedWith) {
    console.log("tmp/restart.txt changed: exiting so the host starts the new build");
    process.exit(0);
  }
}, 5000).unref();
