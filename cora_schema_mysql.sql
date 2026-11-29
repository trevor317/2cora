-- =====================================================================
-- CORA — Collection Optimization and Risk Assessment System
-- Database Schema (MySQL 8.0+ syntax)
--
-- 12 tables. ACCOUNT is the central hub. RISK_PARAMETERS is
-- organization-scoped and feeds RISK_SCORE, so every calculated score
-- can be traced back to the weight configuration that produced it.
-- RISK_SCORE is intentionally one-to-many from ACCOUNT (not one-to-one)
-- to preserve score history over time.
--
-- Notes:
--   - IDs use CHAR(36) storing UUID strings, generated with UUID().
--     DEFAULT (UUID()) requires MySQL 8.0.13 or later.
--   - CHECK constraints require MySQL 8.0.16 or later; on older
--     versions they are parsed but silently ignored.
--   - `USER` is a reserved word in MySQL, so it is backtick-quoted
--     everywhere it's used.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS cora_db;
USE cora_db;

-- ---------------------------------------------------------------------
-- ORGANIZATION
-- ---------------------------------------------------------------------
CREATE TABLE ORGANIZATION (
    Organization_ID     CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_Name   VARCHAR(150) NOT NULL,
    -- Values come from includes/company_types.php: microfinance, sacco, bank,
    -- real_estate, retail, utilities, telecom, healthcare, education,
    -- agriculture, logistics, insurance, other.
    Organization_Type   VARCHAR(50)  NOT NULL DEFAULT 'microfinance',
    Is_Active           TINYINT(1)   NOT NULL DEFAULT 1,
    Created_At          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ---------------------------------------------------------------------
-- USER  (staff: admin, branch manager, loan officer, collections officer)
-- ---------------------------------------------------------------------
CREATE TABLE `USER` (
    User_ID                 CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID         CHAR(36) NOT NULL,
    Role_ID                 VARCHAR(50) NOT NULL,
    Full_Name               VARCHAR(150) NOT NULL,
    Email                   VARCHAR(150) UNIQUE,
    Password_Hash           VARCHAR(255) NOT NULL,
    -- Presence, not a preference: 'available' while signed in with a fresh
    -- heartbeat, 'offline' otherwise, 'logged_in' for the platform owner.
    Status                  VARCHAR(20) NOT NULL DEFAULT 'offline'
        CHECK (Status IN ('offline', 'logged_in', 'available')),
    Is_Active               TINYINT(1) NOT NULL DEFAULT 1,
    Must_Change_Password    TINYINT(1) NOT NULL DEFAULT 0,
    Last_Seen_At            DATETIME NULL,
    Status_Changed_At       DATETIME NULL,
    Created_At              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- CUSTOMER  (borrower)
-- ---------------------------------------------------------------------
CREATE TABLE CUSTOMER (
    Customer_ID     CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID CHAR(36) NOT NULL,
    Full_Name       VARCHAR(150) NOT NULL,
    First_Name      VARCHAR(75) NULL,
    Last_Name       VARCHAR(75) NULL,
    Phone           VARCHAR(30) NOT NULL,
    Do_Not_Contact  TINYINT(1) NOT NULL DEFAULT 0,
    External_Customer_ID VARCHAR(50) NULL,
    Created_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_customer_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- RISK_PARAMETERS  (admin-configurable scoring weights, per organization)
-- ---------------------------------------------------------------------
CREATE TABLE RISK_PARAMETERS (
    Param_ID        CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID CHAR(36) NOT NULL,
    Parameter_Name  VARCHAR(100) NOT NULL,
    Weight          INT NOT NULL CHECK (Weight BETWEEN 0 AND 100),
    Updated_By      CHAR(36),
    Updated_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_params_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_params_user FOREIGN KEY (Updated_By)
        REFERENCES `USER`(User_ID)
);

-- ---------------------------------------------------------------------
-- ACCOUNT  (loan account — the central hub of the schema)
-- ---------------------------------------------------------------------
CREATE TABLE ACCOUNT (
    Account_ID            CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Customer_ID            CHAR(36) NOT NULL,
    Outstanding_Balance    DECIMAL(14, 2) NOT NULL DEFAULT 0,
    Principal_Amount       DECIMAL(14, 2) NOT NULL DEFAULT 0,
    Total_Payable          DECIMAL(14, 2) NOT NULL DEFAULT 0,
    Amount_Paid            DECIMAL(14, 2) NOT NULL DEFAULT 0,
    Instalment_Amount      DECIMAL(14, 2) NOT NULL DEFAULT 0,
    Loan_Reference         VARCHAR(50) NULL,
    Imported_Broken_Promises INT NOT NULL DEFAULT 0,
    Imported_Failed_Attempts INT NOT NULL DEFAULT 0,
    Import_Batch_ID        CHAR(36) NULL,
    Last_Imported_At       DATETIME NULL,
    Due_Date               DATE NOT NULL,
    Days_Overdue           INT NOT NULL DEFAULT 0,
    Missed_Instalments     INT NOT NULL DEFAULT 0,
    Created_At             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_account_customer FOREIGN KEY (Customer_ID)
        REFERENCES CUSTOMER(Customer_ID) ON DELETE CASCADE
);

-- ---------------------------------------------------------------------
-- PAYMENT
-- ---------------------------------------------------------------------
CREATE TABLE PAYMENT (
    Payment_ID   CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Account_ID   CHAR(36) NOT NULL,
    Amount       DECIMAL(14, 2) NOT NULL CHECK (Amount > 0),
    Date         DATE NOT NULL DEFAULT (CURRENT_DATE),
    Status       VARCHAR(20) NOT NULL DEFAULT 'valid'
        CHECK (Status IN ('valid', 'voided')),
    Method       VARCHAR(50) NOT NULL DEFAULT 'cash',
    Reference    VARCHAR(100) NULL,
    Notes        TEXT NULL,
    Recorded_By  CHAR(36) NULL,
    Void_Reason  VARCHAR(255) NULL,
    Voided_By    CHAR(36) NULL,
    Voided_At    DATETIME NULL,
    Created_At   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payment_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE CASCADE,
    CONSTRAINT fk_payment_recorded_by FOREIGN KEY (Recorded_By)
        REFERENCES `USER`(User_ID) ON DELETE SET NULL,
    CONSTRAINT fk_payment_voided_by FOREIGN KEY (Voided_By)
        REFERENCES `USER`(User_ID) ON DELETE SET NULL
);

-- ---------------------------------------------------------------------
-- COLLECTION_ATTEMPT
-- ---------------------------------------------------------------------
CREATE TABLE COLLECTION_ATTEMPT (
    Attempt_ID      CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID CHAR(36) NOT NULL,
    Account_ID      CHAR(36) NOT NULL,
    Officer_ID      CHAR(36) NOT NULL,
    Channel         VARCHAR(30) NOT NULL,
    Outcome         VARCHAR(50) NOT NULL,
    Attempt_Date    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_attempt_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_attempt_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE CASCADE,
    CONSTRAINT fk_attempt_officer FOREIGN KEY (Officer_ID)
        REFERENCES `USER`(User_ID)
);

-- ---------------------------------------------------------------------
-- TASK_ASSIGNMENT
-- ---------------------------------------------------------------------
CREATE TABLE TASK_ASSIGNMENT (
    Task_ID                 CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID         CHAR(36) NOT NULL,
    Account_ID              CHAR(36) NOT NULL,
    Officer_ID              CHAR(36) NOT NULL,
    Status                  VARCHAR(20) NOT NULL DEFAULT 'open'
        CHECK (Status IN ('open', 'in_progress', 'completed', 'reassigned')),
    Assigned_At             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Assigned_By             CHAR(36) NULL,
    Assignment_Type         VARCHAR(20) NOT NULL DEFAULT 'auto',
    Priority_At_Assignment  VARCHAR(20) NULL,
    Score_At_Assignment     INT NULL,
    Workload_Points         INT NOT NULL DEFAULT 1,
    Started_At              DATETIME NULL,
    Completed_At            DATETIME NULL,
    Completion_Note         TEXT NULL,
    Released_At             DATETIME NULL,
    Released_By             CHAR(36) NULL,
    Release_Reason          VARCHAR(255) NULL,
    CONSTRAINT fk_task_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_task_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE CASCADE,
    CONSTRAINT fk_task_officer FOREIGN KEY (Officer_ID)
        REFERENCES `USER`(User_ID)
);

-- ---------------------------------------------------------------------
-- RISK_SCORE  (one-to-many from ACCOUNT — preserves score history)
-- ---------------------------------------------------------------------
CREATE TABLE risk_score (
    riskscore_id      CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    account_id        CHAR(36) NOT NULL,
    param_id          CHAR(36),
    score             INT NOT NULL CHECK (score BETWEEN 0 AND 100),
    priority_level    VARCHAR(20) NOT NULL
        CHECK (priority_level IN ('Low', 'Medium', 'High', 'Critical')),
    calculation_date  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    weights_snapshot  TEXT,
    trigger_event     VARCHAR(50),
    CONSTRAINT fk_riskscore_account FOREIGN KEY (account_id)
        REFERENCES account(account_id) ON DELETE CASCADE,
    CONSTRAINT fk_riskscore_param FOREIGN KEY (param_id)
        REFERENCES risk_parameters(param_id)
);

-- ---------------------------------------------------------------------
-- MESSAGE
-- ---------------------------------------------------------------------
CREATE TABLE MESSAGE (
    Message_ID       CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID  CHAR(36) NOT NULL,
    Account_ID       CHAR(36) NOT NULL,
    User_ID          CHAR(36) NULL,
    Customer_Phone   VARCHAR(30) NOT NULL,
    Channel          VARCHAR(30) NOT NULL,
    Direction        VARCHAR(10) NOT NULL DEFAULT 'outbound'
        CHECK (Direction IN ('outbound', 'inbound')),
    Body             TEXT,
    Delivery_Status  VARCHAR(20) NOT NULL DEFAULT 'pending'
        CHECK (Delivery_Status IN ('pending', 'sent', 'delivered', 'read', 'failed', 'blocked')),
    Segments         INT NOT NULL DEFAULT 1,
    Provider         VARCHAR(50) NULL,
    Error_Message    VARCHAR(255) NULL,
    Sent_Date        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_message_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_message_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE CASCADE,
    CONSTRAINT fk_message_user FOREIGN KEY (User_ID)
        REFERENCES `USER`(User_ID) ON DELETE SET NULL
);

-- ---------------------------------------------------------------------
-- PROMISE_TO_PAY
-- ---------------------------------------------------------------------
CREATE TABLE PROMISE_TO_PAY (
    Promise_ID      CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Account_ID      CHAR(36) NOT NULL,
    Promised_Date   DATE NOT NULL,
    Status          VARCHAR(20) NOT NULL DEFAULT 'pending'
        CHECK (Status IN ('pending', 'fulfilled', 'broken')),
    Created_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Recorded_By     CHAR(36),
    Resolved_At     DATETIME,
    Notes           VARCHAR(255),
    CONSTRAINT fk_promise_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE CASCADE,
    CONSTRAINT fk_promise_recorder FOREIGN KEY (Recorded_By)
        REFERENCES `USER`(User_ID)
);

-- ---------------------------------------------------------------------
-- ACTIVITY_LOG  (audit trail — who did what, and when)
-- ---------------------------------------------------------------------
CREATE TABLE ACTIVITY_LOG (
    Log_ID          CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID CHAR(36) NOT NULL,
    User_ID         CHAR(36),
    Account_ID      CHAR(36),
    Action          VARCHAR(100) NOT NULL,
    Description     TEXT,
    IP_Address      VARCHAR(45) NULL,
    Timestamp       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_log_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_log_user FOREIGN KEY (User_ID)
        REFERENCES `USER`(User_ID),
    CONSTRAINT fk_log_account FOREIGN KEY (Account_ID)
        REFERENCES ACCOUNT(Account_ID) ON DELETE SET NULL
);

-- ---------------------------------------------------------------------
-- IMPORT_BATCH  (one spreadsheet upload: mapping, counters, lifecycle)
-- ---------------------------------------------------------------------
CREATE TABLE IMPORT_BATCH (
    Batch_ID        CHAR(36) PRIMARY KEY DEFAULT (UUID()),
    Organization_ID CHAR(36) NOT NULL,
    Uploaded_By     CHAR(36) NOT NULL,
    File_Name       VARCHAR(255) NOT NULL,
    File_Hash       CHAR(64) NOT NULL,
    Status          VARCHAR(20) NOT NULL DEFAULT 'uploaded',
    Headers         LONGTEXT NULL,
    Mapping         LONGTEXT NULL,
    Options         LONGTEXT NULL,
    Rows_Total      INT NOT NULL DEFAULT 0,
    Rows_Create     INT NOT NULL DEFAULT 0,
    Rows_Update     INT NOT NULL DEFAULT 0,
    Rows_Unchanged  INT NOT NULL DEFAULT 0,
    Rows_Warning    INT NOT NULL DEFAULT 0,
    Rows_Error      INT NOT NULL DEFAULT 0,
    Rows_Committed  INT NOT NULL DEFAULT 0,
    Scoring_Total   INT NOT NULL DEFAULT 0,
    Scoring_Done    INT NOT NULL DEFAULT 0,
    Created_At      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Committed_At    DATETIME NULL,
    CONSTRAINT fk_import_org FOREIGN KEY (Organization_ID)
        REFERENCES ORGANIZATION(Organization_ID) ON DELETE CASCADE,
    CONSTRAINT fk_import_user FOREIGN KEY (Uploaded_By)
        REFERENCES `USER`(User_ID)
);

-- ---------------------------------------------------------------------
-- IMPORT_ROW  (staged spreadsheet row, deleted after commit/expiry)
-- ---------------------------------------------------------------------
CREATE TABLE IMPORT_ROW (
    Row_ID      BIGINT AUTO_INCREMENT PRIMARY KEY,
    Batch_ID    CHAR(36) NOT NULL,
    Source_Row  INT NOT NULL,
    Raw_Data    LONGTEXT NULL,
    Parsed_Data LONGTEXT NULL,
    Row_Status  VARCHAR(10) NULL,
    Action      VARCHAR(10) NULL,
    Messages    TEXT NULL,
    Account_ID  CHAR(36) NULL,
    Customer_ID CHAR(36) NULL,
    CONSTRAINT fk_importrow_batch FOREIGN KEY (Batch_ID)
        REFERENCES IMPORT_BATCH(Batch_ID) ON DELETE CASCADE
);

-- =====================================================================
-- Indexes — speed up the lookups CORA relies on most:
-- ranking overdue accounts and pulling an account's full activity.
-- =====================================================================
CREATE INDEX idx_account_customer        ON ACCOUNT(Customer_ID);
CREATE INDEX idx_account_loan_reference  ON ACCOUNT(Loan_Reference);
CREATE INDEX idx_customer_org_external   ON CUSTOMER(Organization_ID, External_Customer_ID);
CREATE INDEX idx_customer_org_phone      ON CUSTOMER(Organization_ID, Phone);
CREATE INDEX idx_importrow_batch_status  ON IMPORT_ROW(Batch_ID, Row_Status);
CREATE INDEX idx_import_batch_org        ON IMPORT_BATCH(Organization_ID, Created_At);
CREATE INDEX idx_account_days_overdue    ON ACCOUNT(Days_Overdue);
CREATE INDEX idx_payment_account         ON PAYMENT(Account_ID);
CREATE INDEX idx_payment_date_status     ON PAYMENT(Date, Status);
CREATE INDEX idx_collection_account      ON COLLECTION_ATTEMPT(Account_ID);
CREATE INDEX idx_collection_officer      ON COLLECTION_ATTEMPT(Officer_ID);
CREATE INDEX idx_task_account            ON TASK_ASSIGNMENT(Account_ID);
CREATE INDEX idx_task_officer            ON TASK_ASSIGNMENT(Officer_ID);
CREATE INDEX idx_task_status             ON TASK_ASSIGNMENT(Status);
CREATE INDEX idx_riskscore_account       ON RISK_SCORE(Account_ID);
CREATE INDEX idx_riskscore_param         ON RISK_SCORE(Param_ID);
CREATE INDEX idx_riskscore_calcdate      ON RISK_SCORE(Account_ID, Calculation_Date);
CREATE INDEX idx_message_account         ON MESSAGE(Account_ID);
CREATE INDEX idx_message_org_date        ON MESSAGE(Organization_ID, Sent_Date);
CREATE INDEX idx_promise_account         ON PROMISE_TO_PAY(Account_ID);
CREATE INDEX idx_activity_account        ON ACTIVITY_LOG(Account_ID);
CREATE INDEX idx_activity_user           ON ACTIVITY_LOG(User_ID);
CREATE INDEX idx_activity_org_time       ON ACTIVITY_LOG(Organization_ID, Timestamp);