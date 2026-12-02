CREATE TABLE IF NOT EXISTS debit_config (
    subscriberId TEXT PRIMARY KEY NOT NULL,
    codes TEXT NOT NULL,
    loseResponse INTEGER NOT NULL,
    delayMs INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS debits (
    externalTrxId TEXT PRIMARY KEY NOT NULL,
    subscriberId TEXT NOT NULL,
    amount TEXT NOT NULL,
    currency TEXT NOT NULL,
    referenceId TEXT UNIQUE NOT NULL,
    internalTrxId TEXT UNIQUE NOT NULL,
    timeStamp TEXT NOT NULL,
    statusCode TEXT NOT NULL CHECK (statusCode = 'S1000')
);

CREATE TABLE IF NOT EXISTS attempts (
    id INTEGER PRIMARY KEY,
    externalTrxId TEXT NOT NULL,
    subscriberId TEXT NOT NULL,
    amount TEXT NOT NULL,
    currency TEXT NOT NULL,
    referenceId TEXT,
    statusCode TEXT NOT NULL,
    timeStamp TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS attempt_keys ON attempts (externalTrxId, id);

CREATE TABLE IF NOT EXISTS sms (
    id INTEGER PRIMARY KEY,
    subscriberId TEXT NOT NULL,
    sourceAddress TEXT NOT NULL,
    message TEXT NOT NULL,
    timeStamp TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS subscriptions (
    id INTEGER PRIMARY KEY,
    subscriberId TEXT NOT NULL,
    action TEXT NOT NULL CHECK (action IN ('0', '1')),
    subscriptionStatus TEXT NOT NULL,
    timeStamp TEXT NOT NULL
);
