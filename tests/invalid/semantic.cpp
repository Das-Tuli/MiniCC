#include <iostream>
#include <string>
using namespace std;

class A { public: int v; void f(int x) {} };

int main() {
    A a;
    a.g();
    a.f();
    string s = 5;
    int n = "text";
    int z = undefinedVar + 1;
    int dup = 1;
    int dup = 2;
    double d = 2.5 % 2;
    return 0;
}
