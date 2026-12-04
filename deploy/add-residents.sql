-- DocuNest: add residents from DATA OF RESIDENTS.xlsx (2026-10-22)
-- Import in phpMyAdmin on the live site. Safe to run more than once: people already on record
-- (same first name + last name + birth date) or resident numbers already in use are skipped.
SET NAMES utf8mb4;

INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00001','Roboth','Reyes','Cebrero','Sr.','1987-05-22','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Roboth' AND last_name = 'Cebrero' AND date_of_birth = '1987-05-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00002','Jhennehel','Sorete','Pejermen',NULL,'1988-08-22','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jhennehel' AND last_name = 'Pejermen' AND date_of_birth = '1988-08-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00003','Boyeth','Pejermen','Cebrero','Jr.','2009-06-30','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Boyeth' AND last_name = 'Cebrero' AND date_of_birth = '2009-06-30');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00004','St. Thea','Pejermen','Cebrero',NULL,'2010-08-25','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'St. Thea' AND last_name = 'Cebrero' AND date_of_birth = '2010-08-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00005','Zorex','Pejermen','Cebrero',NULL,'2012-12-06','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Zorex' AND last_name = 'Cebrero' AND date_of_birth = '2012-12-06');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00006','Ked','Pejermen','Cebrero',NULL,'2014-05-30','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ked' AND last_name = 'Cebrero' AND date_of_birth = '2014-05-30');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00007','Althea Gray','Pejermen','Cebrero',NULL,'2023-08-14','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Althea Gray' AND last_name = 'Cebrero' AND date_of_birth = '2023-08-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00008','Mary Ann','Sambo','Sereño',NULL,'2009-04-20','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Mary Ann' AND last_name = 'Sereño' AND date_of_birth = '2009-04-20');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00009','Rodrigo','Punsuelo','Gelio',NULL,'1966-07-23','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rodrigo' AND last_name = 'Gelio' AND date_of_birth = '1966-07-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00010','Sylvia','Patnaro','Tanjay',NULL,'1968-04-17','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Sylvia' AND last_name = 'Tanjay' AND date_of_birth = '1968-04-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00011','John Emanuel',NULL,'Avendaño',NULL,'2011-01-13','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'John Emanuel' AND last_name = 'Avendaño' AND date_of_birth = '2011-01-13');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00012','Miel Beatriz','Avendaño','Gelio',NULL,'2012-12-08','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Miel Beatriz' AND last_name = 'Gelio' AND date_of_birth = '2012-12-08');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00013','Garry','Rubia','Danieles',NULL,'1979-11-25','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Garry' AND last_name = 'Danieles' AND date_of_birth = '1979-11-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00014','Eldigardo','Roncala','Angca',NULL,'1981-09-10','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eldigardo' AND last_name = 'Angca' AND date_of_birth = '1981-09-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00015','Dominador','Timbas','Morga',NULL,'1973-03-19','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Dominador' AND last_name = 'Morga' AND date_of_birth = '1973-03-19');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00016','Fredelyn','Sombilla','Secarro',NULL,'1988-09-21','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Fredelyn' AND last_name = 'Secarro' AND date_of_birth = '1988-09-21');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00017','Julius',NULL,'Secarro',NULL,'2011-07-07','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Julius' AND last_name = 'Secarro' AND date_of_birth = '2011-07-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00018','Jenelyn','Secarro','Morga',NULL,'2012-10-28','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jenelyn' AND last_name = 'Morga' AND date_of_birth = '2012-10-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00019','Danrey','Secarro','Morga',NULL,'2015-12-01','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Danrey' AND last_name = 'Morga' AND date_of_birth = '2015-12-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00020','Kate Elise','Secarro','Morga',NULL,'2025-10-25','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Kate Elise' AND last_name = 'Morga' AND date_of_birth = '2025-10-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00021','Glatza',NULL,'Secarro',NULL,'2007-09-07','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Glatza' AND last_name = 'Secarro' AND date_of_birth = '2007-09-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00022','Frederito','Nonong','Secarro',NULL,'1961-08-05','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Frederito' AND last_name = 'Secarro' AND date_of_birth = '1961-08-05');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00023','Andresa','Capangpangan','Rivera',NULL,'1962-10-15','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Andresa' AND last_name = 'Rivera' AND date_of_birth = '1962-10-15');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00024','Asalou','Capangpangan','Rivera',NULL,NULL,'Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Asalou' AND last_name = 'Rivera' AND date_of_birth IS NULL);
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00025','Ryan','Rivera','Danieles',NULL,'2012-01-22','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ryan' AND last_name = 'Danieles' AND date_of_birth = '2012-01-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00026','Rody','Rivera','Danieles',NULL,'2015-11-25','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rody' AND last_name = 'Danieles' AND date_of_birth = '2015-11-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00027','Kenote',NULL,'Rivera',NULL,'2023-04-11','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Kenote' AND last_name = 'Rivera' AND date_of_birth = '2023-04-11');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00028','Floro','Labriges','Dumalag',NULL,'1971-03-17','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Floro' AND last_name = 'Dumalag' AND date_of_birth = '1971-03-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00029','Maripa','Germino','Dumalag',NULL,'1981-01-07','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Maripa' AND last_name = 'Dumalag' AND date_of_birth = '1981-01-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00030','Cristine','Malbas','Dumalag',NULL,'2003-10-13','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cristine' AND last_name = 'Dumalag' AND date_of_birth = '2003-10-13');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00031','Flora Mae','Malbas','Dumalag',NULL,'2010-02-19','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Flora Mae' AND last_name = 'Dumalag' AND date_of_birth = '2010-02-19');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00032','Gabriel','Malbas','Dumalag',NULL,'2014-10-01','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Gabriel' AND last_name = 'Dumalag' AND date_of_birth = '2014-10-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00033','Marjorie','Malbas','Orejas',NULL,'2004-10-19','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Marjorie' AND last_name = 'Orejas' AND date_of_birth = '2004-10-19');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00034','Ananias','Magalona','Minguita',NULL,'1975-01-06','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ananias' AND last_name = 'Minguita' AND date_of_birth = '1975-01-06');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00035','Jhonna','Geli','Angca',NULL,'1979-08-09','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jhonna' AND last_name = 'Angca' AND date_of_birth = '1979-08-09');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00036','Jhon Andred','Angca','Minguita',NULL,'2016-12-22','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jhon Andred' AND last_name = 'Minguita' AND date_of_birth = '2016-12-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00037','Brent Tobias','Angca','Minguita',NULL,'1999-07-18','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Brent Tobias' AND last_name = 'Minguita' AND date_of_birth = '1999-07-18');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00038','Eva Mae',NULL,'Minguita',NULL,'2000-05-30','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eva Mae' AND last_name = 'Minguita' AND date_of_birth = '2000-05-30');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00039','Jeffrey','Angca','Minguita',NULL,'2020-12-28','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jeffrey' AND last_name = 'Minguita' AND date_of_birth = '2020-12-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00040','Wanly','Hinoriks','Lebores',NULL,'1980-02-07','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Wanly' AND last_name = 'Lebores' AND date_of_birth = '1980-02-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00041','Rosalyn','Mendez','Ostria',NULL,'1981-10-07','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rosalyn' AND last_name = 'Ostria' AND date_of_birth = '1981-10-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00042','Wylyn','Ostria','Lebores',NULL,'2019-12-09','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Wylyn' AND last_name = 'Lebores' AND date_of_birth = '2019-12-09');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00043','Aira Shine','Ostria','Lebores',NULL,'2021-08-22','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Aira Shine' AND last_name = 'Lebores' AND date_of_birth = '2021-08-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00044','Aubrey Mae',NULL,'Ostria',NULL,'2019-10-10','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Aubrey Mae' AND last_name = 'Ostria' AND date_of_birth = '2019-10-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00045','Reynante','Bongabo','Quise',NULL,'1992-11-21','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Reynante' AND last_name = 'Quise' AND date_of_birth = '1992-11-21');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00046','Rose','Mendez','Ostria',NULL,'1993-12-10','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rose' AND last_name = 'Ostria' AND date_of_birth = '1993-12-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00047','Sofia Kate','Ostria','Quise',NULL,'2017-01-25','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Sofia Kate' AND last_name = 'Quise' AND date_of_birth = '2017-01-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00048','Bernardito','Ruizo','Ostria','Sr.','1957-09-22','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Bernardito' AND last_name = 'Ostria' AND date_of_birth = '1957-09-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00049','Imelda','Taganas','Mendez',NULL,'1962-06-08','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Imelda' AND last_name = 'Mendez' AND date_of_birth = '1962-06-08');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00050','Rowelyn','Ostria','Butcon',NULL,'2004-12-04','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rowelyn' AND last_name = 'Butcon' AND date_of_birth = '2004-12-04');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00051','Roel','Ostria','Butcon',NULL,'2006-01-01','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Roel' AND last_name = 'Butcon' AND date_of_birth = '2006-01-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00052','Alpio','Tempo','Hinaton',NULL,'1968-11-07','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Alpio' AND last_name = 'Hinaton' AND date_of_birth = '1968-11-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00053','Eddie','Guerra','Mosquito',NULL,NULL,'Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eddie' AND last_name = 'Mosquito' AND date_of_birth IS NULL);
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00054','Jemboy','Portillo','Cayao',NULL,'1973-09-01','Male','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jemboy' AND last_name = 'Cayao' AND date_of_birth = '1973-09-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00055','Chelle','Gilang','Rubia',NULL,'1979-08-22','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Chelle' AND last_name = 'Rubia' AND date_of_birth = '1979-08-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00056','Gizelle','Rubia','Cayao',NULL,'1988-03-11','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Gizelle' AND last_name = 'Cayao' AND date_of_birth = '1988-03-11');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00057','Aurelia Vivien','Rubia','Cayao',NULL,'2007-08-13','Female','0','active',NULL, NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Aurelia Vivien' AND last_name = 'Cayao' AND date_of_birth = '2007-08-13');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00058','acero','besinga','andoy',NULL,'2003-10-07','Male','0','active','2026-10-21 13:24:58', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'acero' AND last_name = 'andoy' AND date_of_birth = '2003-10-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00059','Renato G.','Apobis','Orejas',NULL,'1988-02-17','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Renato G.' AND last_name = 'Orejas' AND date_of_birth = '1988-02-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00060','Cheryl','Mendez','Ostria',NULL,'1986-06-09','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cheryl' AND last_name = 'Ostria' AND date_of_birth = '1986-06-09');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00061','Renato','Ostria','Orejas','Jr.','2010-02-12','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Renato' AND last_name = 'Orejas' AND date_of_birth = '2010-02-12');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00062','Ella Jane','Ostria','Orejas',NULL,'2011-07-23','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ella Jane' AND last_name = 'Orejas' AND date_of_birth = '2011-07-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00063','Cherry Jane','Ostria','Orejas',NULL,'2022-01-14','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cherry Jane' AND last_name = 'Orejas' AND date_of_birth = '2022-01-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00064','Herilyn','Magalona','Menguita',NULL,'1980-09-10','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Herilyn' AND last_name = 'Menguita' AND date_of_birth = '1980-09-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00065','Jeffrey','Portillo','Cayao',NULL,'1986-05-30','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jeffrey' AND last_name = 'Cayao' AND date_of_birth = '1986-05-30');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00066','Elizabeth','Mendez','Ostria',NULL,'1988-02-14','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Elizabeth' AND last_name = 'Ostria' AND date_of_birth = '1988-02-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00067','Peter John','Ostria','Cayao',NULL,'2010-05-10','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Peter John' AND last_name = 'Cayao' AND date_of_birth = '2010-05-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00068','Alvin Jeff','Ostria','Cayao',NULL,'2011-07-23','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Alvin Jeff' AND last_name = 'Cayao' AND date_of_birth = '2011-07-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00069','Quinn Natalie','Ostria','Cayao',NULL,'2016-12-07','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Quinn Natalie' AND last_name = 'Cayao' AND date_of_birth = '2016-12-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00070','Arnel','Loyo-Loyo','Rosales',NULL,'1984-02-17','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Arnel' AND last_name = 'Rosales' AND date_of_birth = '1984-02-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00071','Meriam',NULL,'Portillo',NULL,'1991-07-22','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Meriam' AND last_name = 'Portillo' AND date_of_birth = '1991-07-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00072','Maricel','Portillo','Rosales',NULL,'2009-08-15','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Maricel' AND last_name = 'Rosales' AND date_of_birth = '2009-08-15');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00073','John Rey','Portillo','Rosales',NULL,'2011-04-14','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'John Rey' AND last_name = 'Rosales' AND date_of_birth = '2011-04-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00074','John Rex','Portillo','Rosales',NULL,'2011-04-14','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'John Rex' AND last_name = 'Rosales' AND date_of_birth = '2011-04-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00075','Micala','Portillo','Rosales',NULL,'2025-07-11','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Micala' AND last_name = 'Rosales' AND date_of_birth = '2025-07-11');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00076','Arnold','Loyo-Loyo','Rosales',NULL,'1990-10-17','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Arnold' AND last_name = 'Rosales' AND date_of_birth = '1990-10-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00077','Jeffrey','Loyo-Loyo','Rosales',NULL,'2002-02-19','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jeffrey' AND last_name = 'Rosales' AND date_of_birth = '2002-02-19');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00078','Perlita','Consuegra','Rafanan',NULL,'1958-02-13','Female','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Perlita' AND last_name = 'Rafanan' AND date_of_birth = '1958-02-13');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00079','Jeffrey','Rafanan','Pengos',NULL,'2007-06-29','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jeffrey' AND last_name = 'Pengos' AND date_of_birth = '2007-06-29');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00080','Reyna',NULL,'Aguis',NULL,'2001-03-26','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Reyna' AND last_name = 'Aguis' AND date_of_birth = '2001-03-26');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00081','Janella Riegna','Aguis','Pengos',NULL,'2025-04-18','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Janella Riegna' AND last_name = 'Pengos' AND date_of_birth = '2025-04-18');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00082','Jeramae','Rafanan','Pengos',NULL,'2008-01-17','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jeramae' AND last_name = 'Pengos' AND date_of_birth = '2008-01-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00083','Reynando','Apasco','Gillo',NULL,'1964-06-04','Male','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Reynando' AND last_name = 'Gillo' AND date_of_birth = '1964-06-04');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00084','Rebecca','Mariono','Asequeta',NULL,'1962-05-21','Female','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rebecca' AND last_name = 'Asequeta' AND date_of_birth = '1962-05-21');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00085','Junard','Butkon','Dagolulan',NULL,'1989-05-05','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Junard' AND last_name = 'Dagolulan' AND date_of_birth = '1989-05-05');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00086','Reah','Asequeta','Gillo',NULL,'1990-09-13','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Reah' AND last_name = 'Gillo' AND date_of_birth = '1990-09-13');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00087','Rhetford James','Gillo','Carael',NULL,'2013-06-12','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rhetford James' AND last_name = 'Carael' AND date_of_birth = '2013-06-12');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00088','Rhean Princess Jane','Gillo','Carael',NULL,'2020-12-15','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rhean Princess Jane' AND last_name = 'Carael' AND date_of_birth = '2020-12-15');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00089','Rhylliegh Jamiah',NULL,'Pagdolulan',NULL,'2025-03-05','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Rhylliegh Jamiah' AND last_name = 'Pagdolulan' AND date_of_birth = '2025-03-05');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00090','Ronald','Bonado','Quise',NULL,'1985-11-16','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ronald' AND last_name = 'Quise' AND date_of_birth = '1985-11-16');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00091','Analou','Balingan','Albia',NULL,'1990-01-21','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Analou' AND last_name = 'Albia' AND date_of_birth = '1990-01-21');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00092','Jaybert','Albia','Baldemor',NULL,'2010-04-19','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jaybert' AND last_name = 'Baldemor' AND date_of_birth = '2010-04-19');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00093','Cristine','Albia','Baldemor',NULL,'2016-07-01','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cristine' AND last_name = 'Baldemor' AND date_of_birth = '2016-07-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00094','Princessanna','Albia','Baldemor',NULL,'2013-03-30','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Princessanna' AND last_name = 'Baldemor' AND date_of_birth = '2013-03-30');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00095','Ghiza','Albia','Quise',NULL,'2021-05-03','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ghiza' AND last_name = 'Quise' AND date_of_birth = '2021-05-03');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00096','Miller','Bonado','Quise',NULL,'1977-01-28','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Miller' AND last_name = 'Quise' AND date_of_birth = '1977-01-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00097','Charys','Nazareno','Quise',NULL,'2013-09-23','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Charys' AND last_name = 'Quise' AND date_of_birth = '2013-09-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00098','Laurino','Malino','Quise',NULL,'1953-08-23','Male','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Laurino' AND last_name = 'Quise' AND date_of_birth = '1953-08-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00099','Enrico','Malino','Toroba',NULL,'1974-04-03','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Enrico' AND last_name = 'Toroba' AND date_of_birth = '1974-04-03');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00100','Sally','Tico','Tandugon',NULL,'1976-01-17','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Sally' AND last_name = 'Tandugon' AND date_of_birth = '1976-01-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00101','Geneses','Tandugon','Toroba',NULL,'2005-08-27','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Geneses' AND last_name = 'Toroba' AND date_of_birth = '2005-08-27');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00102','Irine','Tandugon','Toroba',NULL,'2008-06-08','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Irine' AND last_name = 'Toroba' AND date_of_birth = '2008-06-08');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00103','Gelbert Mart','Tandugon','Toroba',NULL,'2011-03-14','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Gelbert Mart' AND last_name = 'Toroba' AND date_of_birth = '2011-03-14');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00104','Scarlet','Tandugon','Toroba',NULL,'2018-03-26','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Scarlet' AND last_name = 'Toroba' AND date_of_birth = '2018-03-26');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00105','Ruben','Lado','Lozada',NULL,'1961-07-28','Male','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ruben' AND last_name = 'Lozada' AND date_of_birth = '1961-07-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00106','Josefa','Consuegra','Portillo',NULL,'1970-09-17','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Josefa' AND last_name = 'Portillo' AND date_of_birth = '1970-09-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00107','Josephine','Portillo','Lozada',NULL,'2001-10-05','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Josephine' AND last_name = 'Lozada' AND date_of_birth = '2001-10-05');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00108','Trish','Portillo','Lozada',NULL,'2007-02-17','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Trish' AND last_name = 'Lozada' AND date_of_birth = '2007-02-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00109','Roberto','Milo','Palmera',NULL,'1968-01-02','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Roberto' AND last_name = 'Palmera' AND date_of_birth = '1968-01-02');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00110','Ledita','Consuegra','Portillo',NULL,'1968-06-20','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Ledita' AND last_name = 'Portillo' AND date_of_birth = '1968-06-20');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00111','Cristy Jane','Portillo','Palmera',NULL,'2000-12-04','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cristy Jane' AND last_name = 'Palmera' AND date_of_birth = '2000-12-04');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00112','Cristy','Portillo','Palmera',NULL,'1998-09-06','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cristy' AND last_name = 'Palmera' AND date_of_birth = '1998-09-06');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00113','Autum Madison',NULL,'Palmera',NULL,'2018-09-22','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Autum Madison' AND last_name = 'Palmera' AND date_of_birth = '2018-09-22');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00114','Reymar','Portillo','Palmera',NULL,'1993-08-17','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Reymar' AND last_name = 'Palmera' AND date_of_birth = '1993-08-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00115','Jay Han','Ambos','Palmera',NULL,'2021-04-29','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Jay Han' AND last_name = 'Palmera' AND date_of_birth = '2021-04-29');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00116','Bernardito','Mendez','Ostria','Jr.','1990-07-28','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Bernardito' AND last_name = 'Ostria' AND date_of_birth = '1990-07-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00117','Eritchen','Portillo','Palmera',NULL,'1996-11-03','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eritchen' AND last_name = 'Palmera' AND date_of_birth = '1996-11-03');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00118','Tristan Oque','Portillo','Ostria',NULL,'2016-03-28','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Tristan Oque' AND last_name = 'Ostria' AND date_of_birth = '2016-03-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00119','Treyone Drey','Portillo','Ostria',NULL,'2024-09-10','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Treyone Drey' AND last_name = 'Ostria' AND date_of_birth = '2024-09-10');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00120','Eleazar','Culiang','Narreno',NULL,'1977-08-31','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eleazar' AND last_name = 'Narreno' AND date_of_birth = '1977-08-31');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00121','Evelyn','Capunong','Cepriando',NULL,'1983-10-05','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Evelyn' AND last_name = 'Cepriando' AND date_of_birth = '1983-10-05');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00122','Darwin','Escosa','Catamora',NULL,'1985-02-17','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Darwin' AND last_name = 'Catamora' AND date_of_birth = '1985-02-17');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00123','Genevieve','Eliano','Balingan',NULL,'1992-10-27','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Genevieve' AND last_name = 'Balingan' AND date_of_birth = '1992-10-27');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00124','Eyrus','Balingan','Catamora',NULL,'2011-04-09','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Eyrus' AND last_name = 'Catamora' AND date_of_birth = '2011-04-09');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00125','Nash','Balingan','Catamora',NULL,'2014-02-03','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Nash' AND last_name = 'Catamora' AND date_of_birth = '2014-02-03');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00126','Roel','Macda','Camino',NULL,'1990-12-25','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Roel' AND last_name = 'Camino' AND date_of_birth = '1990-12-25');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00127','Cherry Mae','Nazareno','Portillo',NULL,'1993-01-01','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Cherry Mae' AND last_name = 'Portillo' AND date_of_birth = '1993-01-01');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00128','Princess Richel Mae','Portillo','Camino',NULL,'2014-09-18','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Princess Richel Mae' AND last_name = 'Camino' AND date_of_birth = '2014-09-18');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00129','Prince Andrie','Portillo','Camino',NULL,'2017-09-07','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Prince Andrie' AND last_name = 'Camino' AND date_of_birth = '2017-09-07');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00130','Mystin','Portillo','Camino',NULL,'2022-09-28','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Mystin' AND last_name = 'Camino' AND date_of_birth = '2022-09-28');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00131','Shawee','Portillo','Camino',NULL,'2025-06-29','Female','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Shawee' AND last_name = 'Camino' AND date_of_birth = '2025-06-29');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00132','Edilberto','Lubon','Saga',NULL,'1955-05-20','Male','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Edilberto' AND last_name = 'Saga' AND date_of_birth = '1955-05-20');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00133','Virginia',NULL,'Escosa',NULL,'1957-04-23','Female','1','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Virginia' AND last_name = 'Escosa' AND date_of_birth = '1957-04-23');
INSERT IGNORE INTO residents (resident_no,first_name,middle_name,last_name,suffix,date_of_birth,gender,is_senior,status,approved_at, created_at)
  SELECT 'RES-2026-00134','Julios','Escosa','Saga',NULL,'1984-11-12','Male','0','active','2026-10-22 19:06:50', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE first_name = 'Julios' AND last_name = 'Saga' AND date_of_birth = '1984-11-12');
