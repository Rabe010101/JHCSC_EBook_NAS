@echo off
title JHCSC Pagadian E-Books - Open JMeter 5.6.3 GUI
echo Opening Apache JMeter 5.6.3 with Pagadian_Load_Test.jmx ...
cd /d "C:\apache-jmeter-5.6.3\bin"
call jmeter.bat -t "C:\xampp\htdocs\JHCSC_EBook_NAS\tests\jmeter\Pagadian_Load_Test.jmx"
