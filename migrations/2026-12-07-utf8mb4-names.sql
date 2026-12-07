-- Make users' names utf8mb4, fixing the garbled ones (like "stÃ©phanie").
--
-- The users table is latin1 (see ../schema.sql), but its names come in two encodings:
-- some are UTF-8 bytes, which MySQL 8, whose connections default to utf8mb4, takes for
-- Latin-1 and garbles ("é" shows as "Ã©"), and some are true Latin-1. So, per name: keep
-- its bytes if they're valid UTF-8, else convert it from Latin-1. Then make the columns
-- utf8mb4, which can also hold names that Latin-1 can't, like "Łucja".

-- binary, so the bytes stay put while the UPDATEs below sort them out
ALTER TABLE users MODIFY first_name VARBINARY(255), MODIFY last_name VARBINARY(255);

-- valid UTF-8, in hex: each character is a byte below 80, or a lead byte (C2-DF, E0-EF,
-- or F0-F4) followed by 1, 2, or 3 continuation bytes (80-BF), respectively
SET @utf8 = '^([0-7][0-9A-F]|(C[2-9A-F]|D[0-9A-F])[89AB][0-9A-F]|E[0-9A-F]([89AB][0-9A-F]){2}|F[0-4]([89AB][0-9A-F]){3})*$';
UPDATE users SET first_name = CONVERT(CONVERT(first_name USING latin1) USING utf8mb4) WHERE HEX(first_name) NOT REGEXP @utf8;
UPDATE users SET last_name = CONVERT(CONVERT(last_name USING latin1) USING utf8mb4) WHERE HEX(last_name) NOT REGEXP @utf8;

-- fails, changing nothing, if any name still isn't valid UTF-8
ALTER TABLE users MODIFY first_name VARCHAR(255) CHARACTER SET utf8mb4,
	MODIFY last_name VARCHAR(255) CHARACTER SET utf8mb4;
