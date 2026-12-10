@echo off
title JHCSC Pagadian E-Books — Seed Single Data Level
echo ====================================================================
echo  JHCSC PAGADIAN E-BOOKS — MANUAL LEVEL SEEDER (nas_test + Mini PC)
echo ====================================================================
echo   1 = Level 1 (  5,000 DB records  +   776 NAS e-books)
echo   2 = Level 2 ( 25,000 DB records  +   900 NAS e-books)
echo   3 = Level 3 (100,000 DB records  + 1,050 NAS e-books)
echo   4 = Level 4 (250,000 DB records  + 1,250 NAS e-books)
echo   5 = Level 5 (455,723 DB records  + 1,424 NAS e-books)
echo ====================================================================
set /p LV="Enter Level (1-5): "
C:\xampp\php\php.exe "C:\xampp\htdocs\JHCSC_EBook_NAS\tests\seed_load_test.php" --level=%LV%
echo.
echo Open http://127.0.0.1/phpmyadmin -> Database: nas_test -> SQL tab
echo Paste the query from tests\sql_row_count_proof.sql to screenshot!
echo.
pause
