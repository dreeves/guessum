-- Questions for the quals, from the 2010 question data: 12 trivia questions, each in
-- its own category, so one session (10 trivia questions plus a prediction question)
-- leaves 2 unanswered; plus 2 prediction questions and 2 sources. Then 2 users from
-- before 2017.

INSERT INTO questions (id, category, question, prediction, answer, plausible_lower, plausible_upper, decimals, commas, display) VALUES
('planets-Mrcry', 'planets', 'What is the diameter of the planet Mercury in miles?', 0, 3032, 0, 10000000, 0, 1, 1),
('celeb-DrPhlMcgrw', 'celebrities', 'How old is Dr. Phil McGraw?', 0, 19500901, 20, 80, 0, 0, 1),
('olym-Mns100Mtrs', 'olympics', 'What is the Olympic record for the men''s 100 metres, in seconds?', 0, 9.7, 1, 1000, 2, 1, 1),
('inven-ArslCn', 'inventions', 'In what year was the aerosol can invented?', 0, 1926, 1, 2010, 0, 0, 1),
('census100k-Albm', 'census100k', 'In 2008, what percentage of households in Alabama earned more than $100,000 annually?', 0, 14.28, 0, 100, 1, 0, 1),
('book-1', 'books', 'In what year was the book <em>Ulysses</em> by James Joyce published?', 0, 1922, 1900, 2000, 0, 0, 1),
('bestpic-1962', 'bestpics', 'In what year was the movie <em>Lawrence of Arabia</em> released?', 0, 1962, 1920, 2010, 0, 0, 1),
('prez-GrgWshngtn', 'presidents', 'In what year did President George Washington first take office?', 0, 1789, 1776, 2009, 0, 0, 1),
('song-AntThtAShm', 'songs', 'In what year was the song <em>Ain''t That A Shame</em> by Fats Domino released?', 0, 1955, 1900, 2000, 0, 0, 1),
('gest-Bbn', 'gestations', 'What is the gestation period of a baboon, in days?', 0, 187, 10, 1000, 0, 1, 1),
('buildingYear-SrsTwrChcg', 'buildingYear', 'In what year was the following building completed: Sears Tower, Chicago?', 0, 1974, 1800, 2010, 0, 0, 1),
('tvprm-AlfrdHtchcckPrsnts', 'tv-premiers', 'In what year did the television show <em>Alfred Hitchcock Presents</em> first air?', 0, 1955, 1950, 2009, 0, 0, 1);

INSERT INTO questions (id, category, question, prediction, decimals, commas, display) VALUES
('gas-1m', 'gas', 'In 1 month, what will the average price for a gallon of gas be in the United States?', 1, 2, 0, 1),
('unemp-1m', 'unemp', 'In 1 month, what will the unemployment rate be in the United States?', 1, 1, 0, 1);

INSERT INTO sources (category, source) VALUES
('gestations', 'Wikipedia, <em>Gestation period</em>'),
('books', 'Wikipedia, <em>Modern Library 100 Best Novels</em>');

-- Two users from before 2017, each with a finished session. Production's latin1 users
-- table (see ../schema.sql) holds names of two kinds: raw UTF-8 bytes, like Zoë Élan's
-- here, and Latin-1, like Jörg Ölund's.
INSERT INTO users (id, first_name, last_name) VALUES
('legacy-1', X'5A6FC3AB', X'C3896C616E'),  -- "Zoë", "Élan" in UTF-8
('legacy-2', X'4AF67267', X'D66C756E64');  -- "Jörg", "Ölund" in Latin-1
INSERT INTO sessions (id, user_id, score, question_num, ts, completed) VALUES
('legacy-1-session', 'legacy-1', 600, 11, '2016-05-01', 1),
('legacy-2-session', 'legacy-2', 500, 11, '2016-05-01', 1);
