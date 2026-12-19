/* Windows x64 demo launcher. Open the isolated preview in Edge app mode,
   falling back to the default browser. Build with GNU binutils on Linux:
   as --64 -o demo.o demo.s
   ld -mi386pep --subsystem windows -e start --no-insert-timestamp -s -o SchoolDemo.exe demo.o
*/
.intel_syntax noprefix
.text
.global start
start:
 sub rsp, 56
 xor ecx,ecx
 xor edx,edx
 lea r8,[rip+edge]
 lea r9,[rip+args]
 mov qword ptr [rsp+32],0
 mov qword ptr [rsp+40],1
 call [rip+shell]
 cmp rax,32
 ja done
 xor ecx,ecx
 xor edx,edx
 lea r8,[rip+url]
 xor r9d,r9d
 mov qword ptr [rsp+32],0
 mov qword ptr [rsp+40],1
 call [rip+shell]
done:
 xor eax,eax
 add rsp,56
 ret
edge: .asciz "C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe"
args: .ascii "--app="
url: .asciz "https://psysbor1.ru/psyspace/preview/index.html"
.section .idata$2,"aw"
.long lookup - 0x140000000
.long 0,0
.long dll - 0x140000000
.long shell - 0x140000000
.zero 20
lookup: .long func - 0x140000000,0
.quad 0
shell: .long func - 0x140000000,0
.quad 0
dll: .asciz "SHELL32.dll"
.balign 2
func: .short 0
.asciz "ShellExecuteA"
