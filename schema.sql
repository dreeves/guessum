-- creates the guessum database
-- (This is db/create_db.sql from the 2010 calibration repo minus its DROP TABLE
-- statements, so running it on a live database fails instead of wiping it.
-- Production's schema may have drifted since 2010.)

-- latin1: MySQL 5's default charset, so what production's tables got when this ran in
-- 2010 (names in users are utf8mb4 since migrations/2026-12-07-utf8mb4-names.sql)
ALTER DATABASE CHARACTER SET latin1 COLLATE latin1_swedish_ci;

CREATE TABLE users (
	id VARCHAR(255) PRIMARY KEY,
	first_name VARCHAR(255),
	last_name VARCHAR(255),
	category_order TEXT,
	pred_category_order TEXT,
	next_level FLOAT,
	ip VARCHAR(255)
) ENGINE=INNODB;

-- create the guessum bot
INSERT INTO users SET id = 'guessum_bot';

CREATE TABLE sources (
	category VARCHAR(255) PRIMARY KEY,
	source TEXT
) ENGINE=INNODB;

CREATE TABLE questions (
	id VARCHAR(255) PRIMARY KEY,
	category VARCHAR(255),
	question TEXT,
	prediction BOOLEAN,
	answer DOUBLE,
	plausible_lower FLOAT,
	plausible_upper FLOAT,
	mean_score FLOAT,
	sd_score FLOAT,
	decimals TINYINT,
	commas BOOLEAN,
	display BOOLEAN
) ENGINE=INNODB;

CREATE TABLE pred_data (
	category VARCHAR(255),
	thedate DATETIME,
	value DOUBLE,
	UNIQUE (category, thedate)
) ENGINE=INNODB;

CREATE TABLE sessions (
	id VARCHAR(255) PRIMARY KEY,
	user_id VARCHAR(255),
	score FLOAT,
	question_num INT,
	ts DATETIME,
	completed BOOLEAN,
	INDEX(user_id),
	INDEX(score),
	FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=INNODB;

CREATE TABLE responses (
	id BIGINT AUTO_INCREMENT PRIMARY KEY,
	user_id VARCHAR(255),
	question_id VARCHAR(255),
	level FLOAT,
	lower_bound FLOAT,
	upper_bound FLOAT,
	in_interval BOOLEAN,
	score FLOAT,
	ts DATETIME,
	ip VARCHAR(255),
	FOREIGN KEY (user_id) REFERENCES users(id),
	FOREIGN KEY (question_id) REFERENCES questions(id),
	INDEX(user_id,question_id)
)	ENGINE=INNODB;

CREATE TABLE matchups (
	id VARCHAR(255) PRIMARY KEY,
	user_id VARCHAR(255),
	session_id VARCHAR(255),
	question_id VARCHAR(255),
	level FLOAT,
	prediction BOOLEAN,
	response1_id BIGINT,
	response2_id BIGINT,
	score FLOAT,
	create_ts DATETIME,
	submit_ts DATETIME,
	FOREIGN KEY (session_id) REFERENCES sessions(id),
	FOREIGN KEY (user_id) REFERENCES users(id),
	FOREIGN KEY (response1_id) REFERENCES responses(id),
	FOREIGN KEY (response2_id) REFERENCES responses(id)
)	ENGINE=INNODB;
