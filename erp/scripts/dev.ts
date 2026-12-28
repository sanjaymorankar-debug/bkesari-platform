// Practice copy: private database, invented people, this computer only.
import { createApp } from '../src/app.ts';
import { pools } from '../src/db.ts';
import { seed } from '../src/seed.ts';
import { topUp } from '../src/topup.ts';
import { PORT as DB, prepare, secrets, startCluster } from './cluster.ts';
const port = Number(process.env.PORT ?? 4310), db = process.env.ERP_DB ?? 'erp_practice';
startCluster();
const { created } = await prepare(db, process.argv.includes('--reset')), s = secrets(), p = pools({ host: '127.0.0.1', port: DB, database: db, appPw: s.app, authPw: s.auth, healthPw: s.health });
if (created) await seed(p); else await topUp(p);
createApp(p, { dev: true }).listen(port, '127.0.0.1', () => console.log(`Open http://localhost:${port}`));
